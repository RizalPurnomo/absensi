<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Audit\AuditActor;
use App\Domain\Device\DeviceUserCreateResult;
use App\Domain\Device\DeviceUserPushStatus;
use App\Domain\Device\DeviceUserLinkResult;
use App\Domain\Employee\EmployeeSaveResult;
use App\Libraries\Adms\DeviceUserParser;
use App\Libraries\Adms\DeviceUserRecord;
use App\Repositories\AdmsRepository;
use App\Repositories\DeviceUserRepository;
use App\Repositories\EmployeeRepository;
use DateTimeImmutable;

/**
 * Use-case penerimaan data pengguna mesin (`table=USERINFO`).
 *
 * Layer: Service. Parser tetap murni, repository hanya menyimpan, sedangkan
 * service ini menyatukan keduanya: mengurai payload, menautkan PIN ke pegawai
 * yang sudah ada, lalu menyimpan snapshot secara idempoten.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.4 dan §5.5.
 */
final class DeviceUserService
{
    /**
     * @param DeviceUserParser     $parser      parser payload USERINFO
     * @param DeviceUserRepository $repository  penyimpanan snapshot pengguna mesin
     * @param AdmsRepository       $adms        akses pemetaan PIN pegawai
     * @param EmployeeRepository   $employees   akses data pegawai untuk pemetaan
     * @param EmployeeService      $employee    use-case pembuatan pegawai baru
     * @param PinMappingService    $pinMapping  pengisian log lama dan antrian kalkulasi
     */
    public function __construct(
        private readonly DeviceUserParser $parser,
        private readonly DeviceUserRepository $repository,
        private readonly AdmsRepository $adms,
        private readonly EmployeeRepository $employees,
        private readonly EmployeeService $employee,
        private readonly PinMappingService $pinMapping,
    ) {
    }

    /**
     * Memeriksa apakah body `table=OPERLOG` berisi baris pengguna `USER ...`.
     *
     * @param string $body body request mentah dari mesin
     *
     * @return bool true bila ada entri pengguna untuk disimpan ke `device_users`
     */
    public function hasOperlogUsers(string $body): bool
    {
        return $this->parser->hasOperlogUsers($body);
    }

    /**
     * Mengurai dan menyimpan satu body USERINFO atau baris `USER` dari OPERLOG.
     *
     * PIN yang cocok dengan `employees.pin` langsung ditautkan; PIN lain tetap
     * disimpan tanpa `employee_id` agar dapat dipetakan admin pada task
     * berikutnya.
     *
     * @param int               $deviceId    ID device pengirim
     * @param string            $body        body request USERINFO atau OPERLOG
     * @param DateTimeImmutable $now         waktu penerimaan
     * @param bool              $fromOperlog true bila body berasal dari `table=OPERLOG`
     *
     * @return array{received: int, rejected: int, inserted: int, updated: int} ringkasan hasil
     *
     * Contoh: body berisi 3 baris valid dan 1 baris rusak => received 3, rejected 1.
     */
    public function ingest(int $deviceId, string $body, DateTimeImmutable $now, bool $fromOperlog = false): array
    {
        $parsed      = $fromOperlog ? $this->parser->parseOperlog($body) : $this->parser->parse($body);
        $employeeIds = $this->adms->findEmployeeIdsByPins($this->uniquePins($parsed->records));
        $stored      = $this->repository->storeUsers($deviceId, $parsed->records, $employeeIds, $now);

        return [
            'received' => count($parsed->records),
            'rejected' => count($parsed->rejectedLines),
            'inserted' => $stored['inserted'],
            'updated'  => $stored['updated'],
        ];
    }

    /**
     * Mengambil satu halaman pengguna mesin beserta filter halaman admin.
     *
     * Nomor halaman dirapikan agar `?page=999` tidak menampilkan halaman kosong.
     *
     * @param string $search   kata kunci PIN/nama mesin/nama pegawai, atau string kosong
     * @param int    $deviceId ID device, atau 0 untuk semua mesin
     * @param string $mapping  `mapped`, `unmapped`, atau string kosong untuk semua
     * @param int    $page     nomor halaman mulai 1
     * @param int    $perPage  jumlah baris per halaman
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function list(
        string $search,
        int $deviceId,
        string $mapping,
        int $page,
        int $perPage,
    ): array {
        $perPage   = max(1, $perPage);
        $mapping   = in_array($mapping, ['mapped', 'unmapped'], true) ? $mapping : '';
        $total     = $this->repository->countFiltered($search, $deviceId, $mapping);
        $pageCount = max(1, (int) ceil($total / $perPage));
        $page      = min(max(1, $page), $pageCount);

        return [
            'items' => $this->repository->findPage(
                $search,
                $deviceId,
                $mapping,
                $perPage,
                ($page - 1) * $perPage,
            ),
            'total'   => $total,
            'page'    => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Mencari satu pengguna mesin untuk halaman form atau aksi pemetaan.
     *
     * @param int $id ID baris `device_users`
     *
     * @return array<string, mixed>|null baris pengguna mesin, atau null bila tidak ada
     */
    public function find(int $id): ?array
    {
        return $this->repository->findById($id);
    }

    /**
     * Mengambil mesin untuk pilihan filter halaman Pegawai Mesin.
     *
     * @return list<array<string, mixed>> baris `id`, `name`, `serial_number`, `status`
     */
    public function devices(): array
    {
        return $this->repository->findDeviceOptions();
    }

    /**
     * Mengambil pegawai untuk pilihan pemetaan PIN mesin.
     *
     * @return list<array<string, mixed>> baris `id`, `employee_no`, `pin`, `name`, `status`
     */
    public function employees(): array
    {
        return $this->employees->findPinOptions();
    }

    /**
     * Menghubungkan satu PIN pengguna mesin ke pegawai yang sudah ada.
     *
     * Seluruh baris `device_users` dengan PIN sama di semua mesin ikut
     * diperbarui, lalu log lama yang masih tanpa pegawai diisi dan tanggalnya
     * (beserta H-1) diantrikan lewat `PinMappingService`. Log yang sudah
     * dimiliki pegawai lain tidak dipindahkan; hanya baris kosong yang diisi.
     * Baris yang sudah terhubung tidak dipetakan ulang melalui halaman ini.
     *
     * Aturan bisnis: docs/TASKS.md T-033 dan docs/ADMS_PROTOCOL.md §5.5.1.
     *
     * @param int               $userId     ID baris `device_users`
     * @param int               $employeeId ID pegawai tujuan
     * @param DateTimeImmutable $now        waktu pemetaan
     *
     * @return DeviceUserLinkResult hasil pemetaan
     *
     * Contoh: PIN 9999 di dua mesin dihubungkan ke pegawai 5 => kedua baris
     * memakai `employee_id` 5 dan log lama PIN 9999 ikut dimiliki pegawai 5.
     */
    public function linkToEmployee(int $userId, int $employeeId, DateTimeImmutable $now): DeviceUserLinkResult
    {
        $user = $this->repository->findById($userId);

        if ($user === null) {
            return DeviceUserLinkResult::UserNotFound;
        }

        if ($this->employees->findById($employeeId) === null) {
            return DeviceUserLinkResult::EmployeeNotFound;
        }

        if ($user['employee_id'] !== null) {
            return DeviceUserLinkResult::AlreadyLinked;
        }

        $pin = (string) $user['pin'];
        $this->pinMapping->map($pin, $employeeId, $now);

        return DeviceUserLinkResult::Linked;
    }

    /**
     * Menyimpan hasil ack perintah pada baris pengguna mesin terkait.
     *
     * @param int                  $deviceId ID device pengirim ack
     * @param int                  $commandId ID perintah yang diakui
     * @param DeviceUserPushStatus $status   status baru pengguna mesin
     * @param DateTimeImmutable    $now      waktu ack diterima
     *
     * @return int jumlah baris yang berubah
     */
    public function markPushResult(
        int $deviceId,
        int $commandId,
        DeviceUserPushStatus $status,
        DateTimeImmutable $now,
    ): int {
        return $this->repository->markPushResult($deviceId, $commandId, $status, $now);
    }

    /**
     * Membuat pegawai baru dari satu baris pengguna mesin lalu menghubungkannya.
     *
     * PIN diambil dari snapshot mesin, bukan dari input form, agar admin tidak
     * dapat membuat pegawai dengan PIN yang berbeda dari baris yang dipilih.
     * Setelah pegawai tersimpan, seluruh baris dengan PIN tersebut dan log
     * lamanya ikut dipetakan.
     *
     * Aturan bisnis: docs/PRD.md FR-MD-2 dan docs/TASKS.md T-033.
     *
     * @param int                  $userId ID baris `device_users`
     * @param array<string, mixed> $input  data form pegawai tanpa PIN
     * @param DateTimeImmutable    $now    waktu penyimpanan
     * @param AuditActor|null      $actor  pelaku perubahan, atau null untuk proses sistem
     *
     * @return DeviceUserCreateResult hasil pembuatan dan pemetaan
     *
     * Contoh: baris PIN 7777 atas nama "Budi" dibuatkan pegawai E100 => pegawai
     * baru memakai PIN 7777 dan baris mesin langsung terhubung.
     */
    public function createEmployeeForUser(
        int $userId,
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): DeviceUserCreateResult {
        $user = $this->repository->findById($userId);

        if ($user === null) {
            return DeviceUserCreateResult::UserNotFound;
        }

        if ($user['employee_id'] !== null) {
            return DeviceUserCreateResult::AlreadyLinked;
        }

        $pin          = (string) $user['pin'];
        $input['pin'] = $pin;
        $saveResult   = $this->employee->create($input, $now, $actor);

        if ($saveResult !== EmployeeSaveResult::Saved) {
            return $this->mapSaveResult($saveResult);
        }

        $employeeId = $this->employees->findIdByPin($pin);

        if ($employeeId === null) {
            return DeviceUserCreateResult::InvalidData;
        }

        $this->pinMapping->map($pin, $employeeId, $now);

        return DeviceUserCreateResult::Created;
    }

    /**
     * Menerjemahkan kegagalan penyimpanan pegawai ke hasil aksi halaman mesin.
     *
     * @param EmployeeSaveResult $result hasil `EmployeeService::create()` selain Saved
     *
     * @return DeviceUserCreateResult status yang sesuai untuk controller
     */
    private function mapSaveResult(EmployeeSaveResult $result): DeviceUserCreateResult
    {
        return match ($result) {
            EmployeeSaveResult::DuplicateEmployeeNo => DeviceUserCreateResult::DuplicateEmployeeNo,
            EmployeeSaveResult::DuplicatePin        => DeviceUserCreateResult::DuplicatePin,
            EmployeeSaveResult::InvalidDepartment   => DeviceUserCreateResult::InvalidDepartment,
            EmployeeSaveResult::InvalidDate         => DeviceUserCreateResult::InvalidDate,
            default                                 => DeviceUserCreateResult::InvalidData,
        };
    }

    /**
     * Mengambil PIN unik dari daftar record pengguna mesin.
     *
     * @param list<DeviceUserRecord> $records record hasil parsing
     *
     * @return list<string> PIN unik
     */
    private function uniquePins(array $records): array
    {
        return array_values(array_unique(array_map(
            static fn (DeviceUserRecord $record): string => $record->pin,
            $records,
        )));
    }
}
