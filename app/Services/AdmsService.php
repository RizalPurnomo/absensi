<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\Adms\AdmsParser;
use App\Libraries\Adms\AdmsProtocol;
use App\Libraries\Adms\AdmsResponseBuilder;
use App\Libraries\Adms\AdmsResult;
use App\Domain\Device\DeviceUserPushStatus;
use App\Libraries\Adms\AttlogRecord;
use App\Repositories\AdmsRepository;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;

/**
 * Use-case endpoint ADMS: handshake, penerimaan log, polling perintah, dan
 * laporan hasil perintah.
 *
 * Layer: Service. Controller hanya membaca parameter request; seluruh aturan
 * protokol (registrasi device, penyimpanan idempoten, antrian kalkulasi, dan
 * pembaruan status perintah) dipusatkan di sini.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.3-§5.6.
 */
final class AdmsService
{
    /** Path handshake dan penerimaan data. */
    private const PATH_CDATA = '/iclock/cdata';

    /** Path polling perintah. */
    private const PATH_GETREQUEST = '/iclock/getrequest';

    /** Path laporan hasil perintah. */
    private const PATH_DEVICECMD = '/iclock/devicecmd';

    /** Metode HTTP handshake dan polling. */
    private const METHOD_GET = 'GET';

    /** Metode HTTP pengiriman data dan hasil perintah. */
    private const METHOD_POST = 'POST';

    /** Status device aktif; hanya device aktif yang meng-enqueue kalkulasi. */
    private const DEVICE_ACTIVE = 'active';

    /** Status device nonaktif; data tidak disimpan. */
    private const DEVICE_DISABLED = 'disabled';

    /** Kunci pengaturan auto-register mesin baru. */
    private const SETTING_AUTO_REGISTER = 'adms_auto_register';

    /** Kunci pengaturan zona waktu perusahaan. */
    private const SETTING_COMPANY_TIMEZONE = 'company_timezone';

    /** Zona waktu cadangan bila data device tidak valid. */
    private const DEFAULT_TIMEZONE = 'Asia/Jakarta';

    /** Batas kolom `raw_logs.raw_line`. */
    private const RAW_LINE_MAX_LENGTH = 255;

    /** Batas kolom `raw_logs.work_code`. */
    private const WORK_CODE_MAX_LENGTH = 20;

    /** Pola stamp yang aman disimpan pada `devices.last_attlog_stamp`. */
    private const STAMP_PATTERN = '/^[A-Za-z0-9_.:-]{1,30}$/';

    /**
     * @param AdmsRepository         $repository  akses data device, log, dan perintah
     * @param AdmsParser             $parser      parser payload ADMS
     * @param AdmsResponseBuilder    $responses   penyusun teks balasan protokol
     * @param CalculationService     $calculation pengelola antrian kalkulasi
     * @param DeviceUserService      $deviceUsers pengelola data pengguna mesin
     */
    public function __construct(
        private readonly AdmsRepository $repository,
        private readonly AdmsParser $parser,
        private readonly AdmsResponseBuilder $responses,
        private readonly CalculationService $calculation,
        private readonly DeviceUserService $deviceUsers,
    ) {
    }

    /**
     * Memproses handshake `GET /iclock/cdata`.
     *
     * Device baru didaftarkan berstatus `pending` bila
     * `settings.adms_auto_register = 1`; bila tidak, request ditolak 403.
     *
     * @param string                 $serialNumber serial number mesin
     * @param string                 $ipAddress    alamat IP mesin
     * @param string                 $pushVersion  nilai parameter `pushver`
     * @param string                 $queryString  query string mentah untuk log
     * @param DateTimeImmutable|null $now          waktu request, null berarti waktu sekarang
     *
     * @return AdmsResult konfigurasi handshake atau `ERROR` 403
     */
    public function handleHandshake(
        string $serialNumber,
        string $ipAddress,
        string $pushVersion,
        string $queryString = '',
        ?DateTimeImmutable $now = null,
    ): AdmsResult {
        $now = $now ?? new DateTimeImmutable();

        $this->recordRequest($serialNumber, self::METHOD_GET, self::PATH_CDATA, $queryString, null, $now);

        if (! $this->isValidSerialNumber($serialNumber)) {
            return AdmsResult::error(403);
        }

        $device = $this->findOrRegisterDevice($serialNumber, $now);

        if ($device === null) {
            return AdmsResult::error(403);
        }

        $this->repository->updateDeviceSeen((int) $device['id'], $now, $ipAddress, $pushVersion);

        return AdmsResult::ok($this->responses->handshake(
            $serialNumber,
            $this->nullableString($device['last_attlog_stamp'] ?? null),
            $this->nullableString($device['last_operlog_stamp'] ?? null),
            $this->timezoneOffsetHours($this->deviceTimezone($device), $now),
        ));
    }

    /**
     * Memproses pengiriman data `POST /iclock/cdata`.
     *
     * ATTLOG dan USERINFO disimpan idempoten setelah transaksi berhasil. Body
     * USERINFO tidak disimpan ke `adms_request_logs` karena dapat memuat
     * password/card mesin. Device `disabled` tetap mendapat `OK` tetapi tidak
     * ada data yang disimpan. Tabel lain hanya dicatat pada `adms_request_logs`
     * lalu dibalas `OK`.
     *
     * @param string                 $serialNumber serial number mesin
     * @param string                 $table        nilai parameter `table`
     * @param string                 $stamp        nilai parameter `Stamp`
     * @param string                 $body         body request
     * @param string                 $queryString  query string mentah untuk log
     * @param DateTimeImmutable|null $now          waktu request, null berarti waktu sekarang
     *
     * @return AdmsResult `OK`, atau `ERROR` 403 bila device tidak dikenal
     */
    public function handlePush(
        string $serialNumber,
        string $table,
        string $stamp,
        string $body,
        string $queryString = '',
        ?DateTimeImmutable $now = null,
    ): AdmsResult {
        $now             = $now ?? new DateTimeImmutable();
        $normalizedTable = strtoupper(trim($table));
        $isUserInfo      = $normalizedTable === AdmsProtocol::USERINFO_TABLE;
        $isOperlogUsers  = $normalizedTable === AdmsProtocol::OPERLOG_TABLE
            && $this->deviceUsers->hasOperlogUsers($body);

        $this->recordRequest(
            $serialNumber,
            self::METHOD_POST,
            self::PATH_CDATA,
            $queryString,
            ($isUserInfo || $isOperlogUsers) ? null : $body,
            $now,
        );

        if (! $this->isValidSerialNumber($serialNumber)) {
            return AdmsResult::error(403);
        }

        $device = $this->repository->findDeviceBySerial($serialNumber);

        if ($device === null) {
            return AdmsResult::error(403);
        }

        $deviceId = (int) $device['id'];
        $status   = (string) $device['status'];

        $this->repository->updateDeviceSeen($deviceId, $now);

        if ($status === self::DEVICE_DISABLED) {
            return AdmsResult::ok();
        }

        if ($isUserInfo || $isOperlogUsers) {
            return $this->handleUserInfoPush($deviceId, $serialNumber, $body, $now, $isOperlogUsers);
        }

        if ($normalizedTable !== AdmsProtocol::ATTLOG_TABLE) {
            return AdmsResult::ok();
        }

        $parsed      = $this->parser->parseAttlog($body);
        $employeeIds = $this->repository->findEmployeeIdsByPins($this->uniquePins($parsed->records));
        $rows        = $this->buildRawLogRows($parsed->records, $employeeIds, $deviceId, $now);
        $inserted    = $this->repository->storePunches($rows, $deviceId, $this->sanitizeStamp($stamp), $now);

        log_message('info', sprintf(
            'ADMS ATTLOG SN=%s valid=%d ditolak=%d baru=%d duplikat=%d',
            $serialNumber,
            count($parsed->records),
            count($parsed->rejectedLines),
            $inserted,
            max(0, count($parsed->records) - $inserted),
        ));

        if ($status === self::DEVICE_ACTIVE) {
            $this->enqueueCalculations($parsed->records, $employeeIds, $now);
        }

        return AdmsResult::ok();
    }

    /**
     * Menyimpan payload USERINFO atau `USER` pada OPERLOG lalu mencatat ringkasan tanpa isi baris.
     *
     * Isi baris tidak pernah dicatat karena dapat memuat password/card. Hanya
     * jumlah diterima, ditolak, baru, dan diperbarui yang masuk log aplikasi.
     *
     * @param int               $deviceId     ID device pengirim
     * @param string            $serialNumber serial number untuk pesan log
     * @param string            $body         body request USERINFO atau OPERLOG
     * @param DateTimeImmutable $now          waktu penerimaan
     * @param bool              $fromOperlog  true bila payload berasal dari `table=OPERLOG`
     *
     * @return AdmsResult selalu `OK`
     */
    private function handleUserInfoPush(
        int $deviceId,
        string $serialNumber,
        string $body,
        DateTimeImmutable $now,
        bool $fromOperlog = false,
    ): AdmsResult {
        $result = $this->deviceUsers->ingest($deviceId, $body, $now, $fromOperlog);

        log_message('info', sprintf(
            'ADMS USERINFO SN=%s valid=%d ditolak=%d baru=%d diperbarui=%d',
            $serialNumber,
            $result['received'],
            $result['rejected'],
            $result['inserted'],
            $result['updated'],
        ));

        return AdmsResult::ok();
    }

    /**
     * Memproses polling perintah `GET /iclock/getrequest`.
     *
     * Perintah `pending` tertua diubah menjadi `sent` dan dikembalikan dalam
     * format `C:<id>:<command_text>`. Bila tidak ada perintah, balasan `OK`.
     *
     * @param string                 $serialNumber serial number mesin
     * @param string                 $queryString  query string mentah untuk log
     * @param DateTimeImmutable|null $now          waktu request, null berarti waktu sekarang
     *
     * @return AdmsResult perintah atau `OK`, atau `ERROR` 403 bila device tidak dikenal
     */
    public function handlePoll(
        string $serialNumber,
        string $queryString = '',
        ?DateTimeImmutable $now = null,
    ): AdmsResult {
        $now = $now ?? new DateTimeImmutable();

        $this->recordRequest($serialNumber, self::METHOD_GET, self::PATH_GETREQUEST, $queryString, null, $now);

        if (! $this->isValidSerialNumber($serialNumber)) {
            return AdmsResult::error(403);
        }

        $device = $this->repository->findDeviceBySerial($serialNumber);

        if ($device === null) {
            return AdmsResult::error(403);
        }

        $this->repository->updateDeviceSeen((int) $device['id'], $now);

        if ((string) $device['status'] === self::DEVICE_DISABLED) {
            return AdmsResult::ok();
        }

        $command = $this->repository->claimNextPendingCommand((int) $device['id'], $now);

        if ($command === null) {
            return AdmsResult::ok();
        }

        try {
            return AdmsResult::ok($this->responses->command($command['id'], $command['command_text']));
        } catch (InvalidArgumentException $exception) {
            log_message('error', 'ADMS perintah tidak valid: {message}', ['message' => $exception->getMessage()]);

            return AdmsResult::ok();
        }
    }

    /**
     * Memproses laporan hasil perintah `POST /iclock/devicecmd`.
     *
     * `Return=0` menandai perintah `done`; nilai lain menjadi `failed`. Hanya
     * perintah milik device pengirim yang boleh diperbarui. Status tersebut
     * juga diteruskan ke `device_users.push_status` bila perintah terkait
     * adalah update nama pegawai.
     *
     * @param string                 $serialNumber serial number mesin
     * @param string                 $body         body berisi baris ID/Return/CMD
     * @param string                 $queryString  query string mentah untuk log
     * @param DateTimeImmutable|null $now          waktu request, null berarti waktu sekarang
     *
     * @return AdmsResult selalu `OK` bila device dikenal
     */
    public function handleCommandResult(
        string $serialNumber,
        string $body,
        string $queryString = '',
        ?DateTimeImmutable $now = null,
    ): AdmsResult {
        $now = $now ?? new DateTimeImmutable();

        $this->recordRequest($serialNumber, self::METHOD_POST, self::PATH_DEVICECMD, $queryString, $body, $now);

        if (! $this->isValidSerialNumber($serialNumber)) {
            return AdmsResult::error(403);
        }

        $device = $this->repository->findDeviceBySerial($serialNumber);

        if ($device === null) {
            return AdmsResult::error(403);
        }

        $deviceId = (int) $device['id'];

        $this->repository->updateDeviceSeen($deviceId, $now);

        foreach ($this->parser->parseCommandResults($body) as $result) {
            $pushStatus = $result['returnCode'] === 0
                ? DeviceUserPushStatus::Done
                : DeviceUserPushStatus::Failed;

            $updated = $this->repository->updateCommandResult(
                $deviceId,
                $result['id'],
                $result['returnCode'],
                $pushStatus->value,
                $now,
            );

            if ($updated) {
                $this->deviceUsers->markPushResult($deviceId, $result['id'], $pushStatus, $now);
            }
        }

        return AdmsResult::ok();
    }

    /**
     * Mencatat request ke `adms_request_logs`.
     *
     * @param string            $serialNumber serial number dari request
     * @param string            $method       metode HTTP
     * @param string            $path         path endpoint
     * @param string            $queryString  query string mentah
     * @param string|null       $body         body request
     * @param DateTimeImmutable $now          waktu penerimaan
     */
    private function recordRequest(
        string $serialNumber,
        string $method,
        string $path,
        string $queryString,
        ?string $body,
        DateTimeImmutable $now,
    ): void {
        $this->repository->insertRequestLog($serialNumber, $method, $path, $queryString, $body, $now);
    }

    /**
     * Mencari device atau mendaftarkannya bila auto-register aktif.
     *
     * @param string            $serialNumber serial number mesin
     * @param DateTimeImmutable $now          waktu handshake
     *
     * @return array<string, mixed>|null device yang ditemukan/dibuat, atau null bila ditolak
     */
    private function findOrRegisterDevice(string $serialNumber, DateTimeImmutable $now): ?array
    {
        $device = $this->repository->findDeviceBySerial($serialNumber);

        if ($device !== null) {
            return $device;
        }

        if (! $this->isAutoRegisterEnabled()) {
            return null;
        }

        $this->repository->createDevice($serialNumber, $this->companyTimezone(), $now);

        return $this->repository->findDeviceBySerial($serialNumber);
    }

    /**
     * Memeriksa apakah auto-register mesin baru diaktifkan pada `settings`.
     *
     * @return bool true bila device baru boleh didaftarkan otomatis
     */
    private function isAutoRegisterEnabled(): bool
    {
        return $this->repository->findSetting(self::SETTING_AUTO_REGISTER) === '1';
    }

    /**
     * Mengambil zona waktu perusahaan dari `settings`.
     *
     * @return string nama zona waktu IANA
     */
    private function companyTimezone(): string
    {
        $timezone = $this->repository->findSetting(self::SETTING_COMPANY_TIMEZONE);

        return $timezone === null || trim($timezone) === '' ? self::DEFAULT_TIMEZONE : trim($timezone);
    }

    /**
     * Mengambil zona waktu device dengan fallback yang aman.
     *
     * @param array<string, mixed> $device baris device
     *
     * @return string nama zona waktu IANA
     */
    private function deviceTimezone(array $device): string
    {
        $timezone = $this->nullableString($device['timezone'] ?? null);

        return $timezone ?? self::DEFAULT_TIMEZONE;
    }

    /**
     * Menghitung offset zona waktu device terhadap UTC dalam jam.
     *
     * @param string            $timezone nama zona waktu IANA
     * @param DateTimeImmutable $now      waktu acuan untuk menghitung offset
     *
     * @return int offset jam yang diterima `AdmsResponseBuilder`
     */
    private function timezoneOffsetHours(string $timezone, DateTimeImmutable $now): int
    {
        try {
            $zone = new DateTimeZone($timezone);
        } catch (Exception) {
            $zone = new DateTimeZone(self::DEFAULT_TIMEZONE);
        }

        return (int) round($now->setTimezone($zone)->getOffset() / 3600);
    }

    /**
     * Memvalidasi serial number dengan pola protokol.
     *
     * @param string $serialNumber serial number dari request
     *
     * @return bool true bila valid
     */
    private function isValidSerialNumber(string $serialNumber): bool
    {
        return preg_match(AdmsProtocol::SERIAL_PATTERN, $serialNumber) === 1;
    }

    /**
     * Mengambil PIN unik dari daftar record tap.
     *
     * @param list<AttlogRecord> $records record hasil parsing
     *
     * @return list<string> PIN unik
     */
    private function uniquePins(array $records): array
    {
        return array_values(array_unique(array_map(
            static fn (AttlogRecord $record): string => $record->pin,
            $records,
        )));
    }

    /**
     * Menyusun baris `raw_logs` dari record hasil parsing.
     *
     * Kolom teks dipotong sesuai batas kolom database agar firmware yang
     * mengirim baris sangat panjang tidak menyebabkan error penyimpanan.
     *
     * @param list<AttlogRecord>  $records     record valid
     * @param array<string, int>  $employeeIds peta PIN => ID pegawai
     * @param int                 $deviceId    ID device pengirim
     * @param DateTimeImmutable   $now         waktu penerimaan
     *
     * @return list<array<string, mixed>> baris siap disimpan
     */
    private function buildRawLogRows(
        array $records,
        array $employeeIds,
        int $deviceId,
        DateTimeImmutable $now,
    ): array {
        return array_map(
            static fn (AttlogRecord $record): array => [
                'device_id'   => $deviceId,
                'pin'         => $record->pin,
                'punch_time'  => $record->punchTime->format('Y-m-d H:i:s'),
                'status_code' => $record->statusCode,
                'verify_type' => $record->verifyType,
                'work_code'   => $record->workCode === null
                    ? null
                    : mb_substr($record->workCode, 0, self::WORK_CODE_MAX_LENGTH),
                'raw_line'    => mb_substr($record->rawLine, 0, self::RAW_LINE_MAX_LENGTH),
                'employee_id' => $employeeIds[$record->pin] ?? null,
                'received_at' => $now->format('Y-m-d H:i:s'),
                'processed_at' => null,
            ],
            $records,
        );
    }

    /**
     * Meng-enqueue tanggal tap dan tanggal sebelumnya untuk setiap record
     * yang sudah terpetakan ke pegawai.
     *
     * Tanggal sebelumnya diperlukan agar shift lintas hari ikut dihitung.
     *
     * @param list<AttlogRecord> $records     record valid
     * @param array<string, int> $employeeIds peta PIN => ID pegawai
     * @param DateTimeImmutable  $now         waktu penambahan antrian
     */
    private function enqueueCalculations(array $records, array $employeeIds, DateTimeImmutable $now): void
    {
        $pairs = [];

        foreach ($records as $record) {
            $employeeId = $employeeIds[$record->pin] ?? null;

            if ($employeeId === null) {
                continue;
            }

            $pairs[] = [
                'employee_id' => $employeeId,
                'work_date'   => $record->punchTime->format('Y-m-d'),
            ];
            $pairs[] = [
                'employee_id' => $employeeId,
                'work_date'   => $record->punchTime->modify('-1 day')->format('Y-m-d'),
            ];
        }

        $this->calculation->enqueueMany($pairs, CalculationService::REASON_RAW_LOG, $now);
    }

    /**
     * Menormalkan nilai stamp agar aman disimpan pada kolom 30 karakter.
     *
     * @param string $stamp nilai parameter `Stamp` dari request
     *
     * @return string|null stamp aman, atau null bila kosong/tidak valid
     */
    private function sanitizeStamp(string $stamp): ?string
    {
        $trimmed = trim($stamp);

        return preg_match(self::STAMP_PATTERN, $trimmed) === 1 ? $trimmed : null;
    }

    /**
     * Mengubah nilai campuran dari database menjadi string atau null.
     *
     * @param mixed $value nilai kolom database
     *
     * @return string|null teks terpangkas, atau null bila kosong/bukan string
     */
    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
