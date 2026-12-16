<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Device\CommandQueueResult;
use App\Domain\Device\DevicePresence;
use App\Domain\Device\DeviceStatus;
use App\Repositories\DeviceRepository;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Use-case manajemen device: daftar, detail, aktivasi, dan antrian perintah.
 *
 * Layer: Service. Controller hanya membaca input dan memilih respons; aturan
 * status, antrian kalkulasi saat aktivasi, serta format perintah mesin berada
 * di sini. Perintah hanya diantrikan untuk device aktif agar tidak tertahan
 * selamanya pada device yang tidak melakukan polling.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.3, docs/BUSINESS_RULES.md §5, dan
 * docs/ADMS_PROTOCOL.md §5.3.
 */
final class DeviceService
{
    /** Jumlah request terakhir yang ditampilkan pada detail device. */
    public const RECENT_REQUEST_LIMIT = 50;

    /** Jumlah perintah terakhir yang ditampilkan pada detail device. */
    public const RECENT_COMMAND_LIMIT = 20;

    /** Perintah reboot yang dikenali firmware. */
    private const REBOOT_COMMAND = 'REBOOT';

    /** Format perintah tarik ulang log ATTLOG untuk rentang tanggal. */
    private const LOG_PULL_COMMAND = 'DATA QUERY ATTLOG StartTime=%s EndTime=%s';

    /** Perintah agar mesin mengirim ulang daftar penggunanya. */
    private const USER_PULL_COMMAND = 'DATA QUERY USERINFO';

    /** Perintah agar mesin memperbarui nama pengguna. */
    public const USER_UPDATE_COMMAND = 'DATA UPDATE USERINFO';

    /** Format isi perintah update nama; TAB dipertahankan sampai ke mesin. */
    private const USER_UPDATE_FORMAT = self::USER_UPDATE_COMMAND . " PIN=%s\tName=%s";

    /** Batas panjang nama pada perintah update. */
    private const USER_NAME_MAX_LENGTH = 150;

    /** Format tanggal masukan form yang diterima. */
    private const DATE_FORMAT = '!Y-m-d';

    /** Format keluaran untuk memastikan tanggal diurai secara ketat. */
    private const DATE_OUTPUT_FORMAT = 'Y-m-d';

    /**
     * @param DeviceRepository   $repository  akses data device dan perintah
     * @param CalculationService $calculation pengelola antrian kalkulasi
     * @param DevicePresence     $presence    penentu status online device
     */
    public function __construct(
        private readonly DeviceRepository $repository,
        private readonly CalculationService $calculation,
        private readonly DevicePresence $presence,
    ) {
    }

    /**
     * Mengambil satu halaman device beserta status online-nya.
     *
     * Halaman dirapikan agar tetap berada dalam rentang yang tersedia,
     * sehingga URL `?page=999` tidak menampilkan halaman kosong.
     *
     * @param string            $search  kata kunci serial/nama/lokasi
     * @param string            $status  status yang dipilih, atau string kosong untuk semua
     * @param int               $page    nomor halaman mulai 1
     * @param int               $perPage jumlah baris per halaman
     * @param DateTimeImmutable $now     waktu acuan status online
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function listDevices(
        string $search,
        string $status,
        int $page,
        int $perPage,
        DateTimeImmutable $now,
    ): array {
        $perPage    = max(1, $perPage);
        $statusEnum = DeviceStatus::tryFrom($status);
        $statusValue = $statusEnum?->value;
        $total      = $this->repository->countFiltered($search, $statusValue);
        $pageCount  = max(1, (int) ceil($total / $perPage));
        $page       = min(max(1, $page), $pageCount);
        $rows       = $this->repository->findPage($search, $statusValue, $perPage, ($page - 1) * $perPage);

        return [
            'items'   => array_map(fn (array $row): array => $this->decorate($row, $now), $rows),
            'total'   => $total,
            'page'    => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Mengambil detail satu device beserta request dan perintah terakhir.
     *
     * @param int               $deviceId ID device
     * @param DateTimeImmutable $now      waktu acuan status online
     *
     * @return array{
     *     device: array<string, mixed>,
     *     requests: list<array<string, mixed>>,
     *     commands: list<array<string, mixed>>
     * }|null detail device, atau null bila tidak ditemukan
     */
    public function detail(int $deviceId, DateTimeImmutable $now): ?array
    {
        $device = $this->repository->findById($deviceId);

        if ($device === null) {
            return null;
        }

        return [
            'device'   => $this->decorate($device, $now),
            'requests' => $this->repository->findRecentRequestLogs(
                (string) $device['serial_number'],
                self::RECENT_REQUEST_LIMIT,
            ),
            'commands' => $this->repository->findRecentCommands($deviceId, self::RECENT_COMMAND_LIMIT),
        ];
    }

    /**
     * Mengaktifkan device dan meng-enqueue seluruh log yang belum diproses.
     *
     * Pengaktifan juga meminta daftar pegawai mesin agar `device_users` segera
     * terisi. Permintaan tidak ditumpuk bila perintah serupa masih menunggu.
     *
     * Pengaktifan device aktif tetap aman dipanggil ulang karena pasangan
     * antrian memakai kunci unik `(employee_id, work_date)`.
     *
     * @param int               $deviceId ID device
     * @param DateTimeImmutable $now      waktu aktivasi
     *
     * @return bool true bila device ditemukan dan diproses
     *
     * Contoh: device pending dengan dua tanggal log => status active dan
     * tanggal beserta H-1 masuk calculation_queue.
     */
    public function activate(int $deviceId, DateTimeImmutable $now): bool
    {
        $device = $this->repository->findById($deviceId);

        if ($device === null) {
            return false;
        }

        if ((string) $device['status'] !== DeviceStatus::Active->value) {
            $this->repository->updateStatus($deviceId, DeviceStatus::Active->value, $now);
            $this->queueUserPullForActiveDevice($deviceId, $now);
        }

        $this->enqueueUnprocessedLogs($deviceId, $now);

        return true;
    }

    /**
     * Menonaktifkan device tanpa menghapus data historisnya.
     *
     * @param int               $deviceId ID device
     * @param DateTimeImmutable $now      waktu perubahan
     *
     * @return bool true bila device ditemukan
     */
    public function deactivate(int $deviceId, DateTimeImmutable $now): bool
    {
        $device = $this->repository->findById($deviceId);

        if ($device === null) {
            return false;
        }

        if ((string) $device['status'] !== DeviceStatus::Disabled->value) {
            $this->repository->updateStatus($deviceId, DeviceStatus::Disabled->value, $now);
        }

        return true;
    }

    /**
     * Mengantrikan perintah reboot untuk device aktif.
     *
     * @param int               $deviceId ID device
     * @param DateTimeImmutable $now      waktu penambahan perintah
     *
     * @return CommandQueueResult hasil penambahan perintah
     */
    public function queueReboot(int $deviceId, DateTimeImmutable $now): CommandQueueResult
    {
        $device = $this->repository->findById($deviceId);

        if ($device === null) {
            return CommandQueueResult::DeviceNotFound;
        }

        if ((string) $device['status'] !== DeviceStatus::Active->value) {
            return CommandQueueResult::DeviceNotActive;
        }

        $this->repository->insertCommand($deviceId, self::REBOOT_COMMAND, $now);

        return CommandQueueResult::Queued;
    }

    /**
     * Mengantrikan perintah tarik ulang log ATTLOG untuk rentang tanggal.
     *
     * Rentang dikirim sebagai waktu awal hari sampai akhir hari agar seluruh
     * tap pada tanggal terakhir ikut terkirim.
     *
     * @param int               $deviceId  ID device
     * @param string            $startDate tanggal awal `Y-m-d`
     * @param string            $endDate   tanggal akhir `Y-m-d`
     * @param DateTimeImmutable $now       waktu penambahan perintah
     *
     * @return CommandQueueResult hasil penambahan perintah
     *
     * Contoh: 2026-11-01 s.d. 2026-11-02 => StartTime=2026-11-01 00:00:00
     * dan EndTime=2026-11-02 23:59:59.
     */
    public function queueLogPull(
        int $deviceId,
        string $startDate,
        string $endDate,
        DateTimeImmutable $now,
    ): CommandQueueResult {
        $device = $this->repository->findById($deviceId);

        if ($device === null) {
            return CommandQueueResult::DeviceNotFound;
        }

        $start = $this->parseDate($startDate);
        $end   = $this->parseDate($endDate);

        if (! $start instanceof DateTimeImmutable || ! $end instanceof DateTimeImmutable || $start > $end) {
            return CommandQueueResult::InvalidDateRange;
        }

        if ((string) $device['status'] !== DeviceStatus::Active->value) {
            return CommandQueueResult::DeviceNotActive;
        }

        $command = sprintf(
            self::LOG_PULL_COMMAND,
            $start->format('Y-m-d') . ' 00:00:00',
            $end->format('Y-m-d') . ' 23:59:59',
        );

        $this->repository->insertCommand($deviceId, $command, $now);

        return CommandQueueResult::Queued;
    }

    /**
     * Mengantrikan perintah agar mesin mengirim ulang daftar penggunanya.
     *
     * Perintah hanya dibuat untuk device aktif dan tidak ditumpuk bila
     * perintah serupa masih `pending`/`sent`. Kiriman USERINFO yang masuk
     * kemudian diolah `DeviceUserService` (lihat T-031).
     *
     * @param int               $deviceId ID device
     * @param DateTimeImmutable $now      waktu penambahan perintah
     *
     * @return CommandQueueResult hasil penambahan perintah
     *
     * Contoh: klik pertama pada device aktif => Queued, klik kedua saat
     * perintah masih menunggu => AlreadyQueued.
     */
    public function queueUserPull(int $deviceId, DateTimeImmutable $now): CommandQueueResult
    {
        $device = $this->repository->findById($deviceId);

        if ($device === null) {
            return CommandQueueResult::DeviceNotFound;
        }

        if ((string) $device['status'] !== DeviceStatus::Active->value) {
            return CommandQueueResult::DeviceNotActive;
        }

        return $this->queueUserPullForActiveDevice($deviceId, $now);
    }

    /**
     * Menyusun teks perintah update nama untuk satu PIN mesin.
     *
     * Nama dibersihkan dari karakter kendali baris dan TAB agar tidak
     * menambah kolom atau baris pada respons `getrequest`.
     *
     * @param string $pin  PIN mesin yang akan diperbarui
     * @param string $name nama yang akan ditampilkan di mesin
     *
     * @return string teks perintah siap diantrikan
     *
     * @throws InvalidArgumentException bila PIN kosong setelah dinetralkan
     *
     * Contoh: pin `1001`, nama `Budi` => `DATA UPDATE USERINFO PIN=1001\tName=Budi`.
     */
    public static function userUpdateCommand(string $pin, string $name): string
    {
        $safePin = preg_replace('/[^A-Za-z0-9_-]/', '', $pin) ?? '';

        if ($safePin === '') {
            throw new InvalidArgumentException('PIN mesin tidak valid untuk perintah update nama.');
        }

        $safeName = trim(str_replace(["\r", "\n", "\t"], ' ', $name));

        return sprintf(
            self::USER_UPDATE_FORMAT,
            $safePin,
            mb_substr($safeName, 0, self::USER_NAME_MAX_LENGTH),
        );
    }

    /**
     * Mengantrikan permintaan daftar pegawai untuk seluruh device aktif.
     *
     * Dipakai cron `device:pull-users`. Device yang masih memiliki perintah
     * serupa di antrian dilewati agar daftar perintah tidak menumpuk.
     *
     * @param DateTimeImmutable $now waktu penambahan perintah
     *
     * @return array{devices: int, queued: int, skipped: int} ringkasan hasil
     *
     * Contoh: 3 device aktif, 1 sudah punya perintah serupa => queued 2, skipped 1.
     */
    public function queueUserPullForAll(DateTimeImmutable $now): array
    {
        $devices = $this->repository->findActiveDevices();
        $queued  = 0;
        $skipped = 0;

        foreach ($devices as $device) {
            $result = $this->queueUserPullForActiveDevice($device['id'], $now);

            if ($result === CommandQueueResult::Queued) {
                $queued++;

                continue;
            }

            $skipped++;
        }

        return [
            'devices' => count($devices),
            'queued'  => $queued,
            'skipped' => $skipped,
        ];
    }

    /**
     * Menyimpan perintah tarik pengguna bila belum ada perintah serupa aktif.
     *
     * @param int               $deviceId ID device aktif
     * @param DateTimeImmutable $now      waktu penambahan perintah
     *
     * @return CommandQueueResult `Queued`, atau `AlreadyQueued` bila sudah ada
     */
    private function queueUserPullForActiveDevice(int $deviceId, DateTimeImmutable $now): CommandQueueResult
    {
        if ($this->repository->hasActiveCommand($deviceId, self::USER_PULL_COMMAND)) {
            return CommandQueueResult::AlreadyQueued;
        }

        $this->repository->insertCommand($deviceId, self::USER_PULL_COMMAND, $now);

        return CommandQueueResult::Queued;
    }

    /**
     * Menambahkan atribut tampilan status pada satu baris device.
     *
     * @param array<string, mixed> $device baris device dari repository
     * @param DateTimeImmutable    $now    waktu acuan status online
     *
     * @return array<string, mixed> device beserta `status_label` dan `is_online`
     */
    private function decorate(array $device, DateTimeImmutable $now): array
    {
        $status = DeviceStatus::tryFrom((string) ($device['status'] ?? ''));

        $device['status_label'] = $status?->label() ?? '-';
        $device['is_online']    = $this->presence->isOnline(
            is_string($device['last_seen_at'] ?? null) ? $device['last_seen_at'] : null,
            $now,
        );

        return $device;
    }

    /**
     * Meng-enqueue tanggal tap dan H-1 untuk log device yang belum diproses.
     *
     * @param int               $deviceId ID device yang baru diaktifkan
     * @param DateTimeImmutable $now      waktu penambahan antrian
     */
    private function enqueueUnprocessedLogs(int $deviceId, DateTimeImmutable $now): void
    {
        $pairs = [];

        foreach ($this->repository->findUnprocessedPunchDates($deviceId) as $row) {
            $workDate = $this->parseDate($row['work_date']);

            if (! $workDate instanceof DateTimeImmutable) {
                continue;
            }

            $pairs[] = [
                'employee_id' => $row['employee_id'],
                'work_date'   => $workDate->format(self::DATE_OUTPUT_FORMAT),
            ];
            $pairs[] = [
                'employee_id' => $row['employee_id'],
                'work_date'   => $workDate->modify('-1 day')->format(self::DATE_OUTPUT_FORMAT),
            ];
        }

        $this->calculation->enqueueMany($pairs, CalculationService::REASON_DEVICE_ACTIVATION, $now);
    }

    /**
     * Mengurai tanggal form secara ketat.
     *
     * @param string $value tanggal berformat `Y-m-d`
     *
     * @return DateTimeImmutable|null tanggal valid, atau null bila tidak valid
     */
    private function parseDate(string $value): ?DateTimeImmutable
    {
        $trimmed = trim($value);
        $date    = DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $trimmed);

        if (! $date instanceof DateTimeImmutable) {
            return null;
        }

        return $date->format(self::DATE_OUTPUT_FORMAT) === $trimmed ? $date : null;
    }
}
