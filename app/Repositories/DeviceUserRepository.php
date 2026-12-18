<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Domain\Device\DeviceStatus;
use App\Domain\Device\DeviceUserPushStatus;
use App\Libraries\Adms\DeviceUserRecord;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

/**
 * Akses data snapshot pengguna mesin pada tabel `device_users`.
 *
 * Layer: Repository. Seluruh query ter-bind memakai Query Builder. Penyimpanan
 * batch dipisahkan menjadi baris baru dan baris yang sudah ada agar
 * `employee_id` hasil pemetaan manual tidak pernah tertimpa nilai NULL.
 *
 * Aturan bisnis: docs/DATABASE.md dan docs/ADMS_PROTOCOL.md §5.4.
 */
final class DeviceUserRepository
{
    /** Batas kolom `device_users.name`. */
    private const NAME_MAX_LENGTH = 150;

    /** Kolom daftar pengguna mesin beserta mesin dan pegawai terkait. */
    private const LIST_COLUMNS = 'du.id, du.device_id, du.pin, du.name, du.privilege, du.employee_id, '
        . 'du.last_command_id, du.push_status, du.first_seen_at, du.last_seen_at, '
        . 'd.name AS device_name, d.serial_number, d.status AS device_status, '
        . 'e.name AS employee_name, e.device_name AS employee_device_name, e.employee_no';

    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah pengguna mesin yang cocok dengan filter halaman.
     *
     * @param string $search   kata kunci PIN/nama mesin/nama pegawai, atau string kosong
     * @param int    $deviceId ID device, atau 0 untuk semua mesin
     * @param string $mapping  `mapped`, `unmapped`, atau string kosong untuk semua
     *
     * @return int jumlah baris yang cocok
     */
    public function countFiltered(string $search, int $deviceId, string $mapping): int
    {
        $builder = $this->listBuilder();

        $this->applyFilters($builder, $search, $deviceId, $mapping);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman pengguna mesin beserta status pemetaannya.
     *
     * @param string $search   kata kunci PIN/nama mesin/nama pegawai, atau string kosong
     * @param int    $deviceId ID device, atau 0 untuk semua mesin
     * @param string $mapping  `mapped`, `unmapped`, atau string kosong untuk semua
     * @param int    $limit    jumlah baris maksimum
     * @param int    $offset   jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris pengguna mesin terurut nama mesin lalu PIN
     */
    public function findPage(
        string $search,
        int $deviceId,
        string $mapping,
        int $limit,
        int $offset,
    ): array {
        $builder = $this->listBuilder();

        $this->applyFilters($builder, $search, $deviceId, $mapping);

        $rows = $builder
            ->orderBy('d.name', 'ASC')
            ->orderBy('du.pin', 'ASC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil daftar PIN dan nama hasil tarikan mesin untuk filter laporan.
     *
     * Satu PIN dikelompokkan sekali lintas mesin; nama diambil dari snapshot
     * mesin terlebih dahulu, lalu nama pegawai jika snapshot mesin kosong.
     *
     * @return list<array{pin: string, name: string|null}> daftar opsi terurut nama lalu PIN
     */
    public function findFilterOptions(): array
    {
        $rows = $this->db->table('device_users du')
            ->select("du.pin, MAX(COALESCE(NULLIF(TRIM(du.name), ''), e.name)) AS name", false)
            ->join('employees e', 'e.id = du.employee_id', 'left')
            ->groupBy('du.pin')
            ->orderBy('name', 'ASC')
            ->orderBy('du.pin', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'pin'  => (string) $row['pin'],
                'name' => $row['name'] === null || trim((string) $row['name']) === '' ? null : trim((string) $row['name']),
            ],
            $rows,
        );
    }

    /**
     * Mencari satu pengguna mesin berdasarkan ID barisnya.
     *
     * @param int $id ID baris `device_users`
     *
     * @return array<string, mixed>|null baris beserta mesin dan pegawai, atau null
     */
    public function findById(int $id): ?array
    {
        $row = $this->listBuilder()
            ->where('du.id', $id)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mengambil pengguna mesin dengan PIN tertentu pada device aktif.
     *
     * @param string $pin PIN mesin yang akan disinkronkan
     *
     * @return list<array<string, mixed>> baris pengguna beserta nama pegawai
     */
    public function findActiveByPin(string $pin): array
    {
        $rows = $this->listBuilder()
            ->where('du.pin', $pin)
            ->where('d.status', DeviceStatus::Active->value)
            ->orderBy('du.device_id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil seluruh pegawai mesin yang terhubung pada device aktif.
     *
     * @return list<array<string, mixed>> baris pengguna siap dikirim namanya
     */
    public function findPushableAll(): array
    {
        $rows = $this->listBuilder()
            ->where('du.employee_id IS NOT NULL', null, false)
            ->where('d.status', DeviceStatus::Active->value)
            ->orderBy('du.device_id', 'ASC')
            ->orderBy('du.pin', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Menandai satu baris pengguna bahwa perintah update nama sudah diantrikan.
     *
     * @param int               $userId    ID baris `device_users`
     * @param int               $commandId ID perintah yang dibuat
     * @param DateTimeImmutable $now       waktu antrian
     */
    public function markPushQueued(int $userId, int $commandId, DateTimeImmutable $now): void
    {
        $this->db->table('device_users')
            ->where('id', $userId)
            ->update([
                'last_command_id' => $commandId,
                'push_status'     => DeviceUserPushStatus::Queued->value,
                'updated_at'      => $now->format('Y-m-d H:i:s'),
            ]);
    }

    /**
     * Menyimpan hasil pengakuan perintah pada baris pengguna terkait.
     *
     * @param int                    $deviceId ID device pengirim ack
     * @param int                    $commandId ID perintah yang diakui
     * @param DeviceUserPushStatus   $status   status `done` atau `failed`
     * @param DateTimeImmutable      $now      waktu ack diterima
     *
     * @return int jumlah baris yang berubah
     */
    public function markPushResult(
        int $deviceId,
        int $commandId,
        DeviceUserPushStatus $status,
        DateTimeImmutable $now,
    ): int {
        $this->db->table('device_users')
            ->where('device_id', $deviceId)
            ->where('last_command_id', $commandId)
            ->update([
                'push_status' => $status->value,
                'updated_at'  => $now->format('Y-m-d H:i:s'),
            ]);

        return $this->db->affectedRows();
    }

    /**
     * Mengambil seluruh mesin untuk pilihan filter halaman.
     *
     * @return list<array<string, mixed>> baris `id`, `name`, `serial_number`, `status`
     */
    public function findDeviceOptions(): array
    {
        $rows = $this->db->table('devices')
            ->select('id, name, serial_number, status')
            ->orderBy('name', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Menghubungkan seluruh baris pengguna mesin dengan PIN tertentu ke pegawai.
     *
     * Pemetaan berlaku lintas mesin karena PIN adalah identitas pengguna pada
     * perangkat, bukan identitas baris. Baris yang sudah terhubung ke pegawai
     * lain ikut diperbarui agar tampilan tidak menyisakan pemetaan lama.
     *
     * @param string            $pin        PIN mesin
     * @param int               $employeeId ID pegawai tujuan
     * @param DateTimeImmutable $now        waktu pemetaan
     *
     * @return int jumlah baris `device_users` yang benar-benar berubah
     */
    public function linkPinToEmployee(string $pin, int $employeeId, DateTimeImmutable $now): int
    {
        $this->db->table('device_users')
            ->where('pin', $pin)
            ->update([
                'employee_id' => $employeeId,
                'updated_at'  => $now->format('Y-m-d H:i:s'),
            ]);

        return $this->db->affectedRows();
    }

    /**
     * Menyimpan snapshot pengguna mesin secara idempoten per `(device_id, pin)`.
     *
     * Baris baru mengisi `first_seen_at` dan `last_seen_at`; baris yang sudah
     * ada hanya memperbarui nama, privilege, waktu terakhir terlihat, dan
     * `employee_id` bila sebelumnya masih kosong. Seluruh operasi dibungkus
     * transaksi agar satu batch tidak tersimpan sebagian.
     *
     * @param int                        $deviceId    ID device pengirim
     * @param list<DeviceUserRecord>     $records     record hasil parsing
     * @param array<string, int>         $employeeIds peta PIN => ID pegawai
     * @param DateTimeImmutable          $now         waktu penerimaan
     *
     * @return array{inserted: int, updated: int} jumlah baris baru dan yang diperbarui
     *
     * @throws RuntimeException bila penyimpanan batch gagal
     */
    public function storeUsers(
        int $deviceId,
        array $records,
        array $employeeIds,
        DateTimeImmutable $now,
    ): array {
        $deduped  = $this->dedupeByPin($records);
        $existing = $this->findExisting($deviceId, array_keys($deduped));
        $nowText  = $now->format('Y-m-d H:i:s');

        $insertRows = [];
        $updateRows = [];

        foreach ($deduped as $pin => $record) {
            $pin = (string) $pin;
            $row = [
                'device_id'   => $deviceId,
                'pin'         => $pin,
                'name'        => $record->name === null ? null : mb_substr($record->name, 0, self::NAME_MAX_LENGTH),
                'privilege'   => $record->privilege,
                'employee_id' => $this->resolveEmployeeId($pin, $existing, $employeeIds),
            ];

            if (! isset($existing[$pin])) {
                $insertRows[] = $row + [
                    'push_status'   => DeviceUserPushStatus::None->value,
                    'first_seen_at' => $nowText,
                    'last_seen_at'  => $nowText,
                    'created_at'    => $nowText,
                    'updated_at'    => null,
                ];

                continue;
            }

            $updateRows[] = $row + [
                'id'         => $existing[$pin]['id'],
                'last_seen_at' => $nowText,
                'updated_at' => $nowText,
            ];
        }

        return $this->persist($insertRows, $updateRows);
    }

    /**
     * Menyimpan baris baru dan pembaruan dalam satu transaksi.
     *
     * @param list<array<string, mixed>> $insertRows baris baru
     * @param list<array<string, mixed>> $updateRows baris lama beserta `id`
     *
     * @return array{inserted: int, updated: int} jumlah baris baru dan yang diperbarui
     *
     * @throws RuntimeException bila penyimpanan gagal
     */
    private function persist(array $insertRows, array $updateRows): array
    {
        $this->db->transBegin();

        try {
            $inserted = 0;

            if ($insertRows !== []) {
                $saved = $this->db->table('device_users')->ignore(true)->insertBatch($insertRows);

                if ($saved === false) {
                    throw new RuntimeException('Gagal menyimpan batch device_users.');
                }

                $inserted = $this->db->affectedRows();
            }

            if ($updateRows !== []) {
                $saved = $this->db->table('device_users')->updateBatch($updateRows, 'id');

                if ($saved === false) {
                    throw new RuntimeException('Gagal memperbarui batch device_users.');
                }
            }

            $this->db->transCommit();

            return ['inserted' => $inserted, 'updated' => count($updateRows)];
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    /**
     * Mengambil baris yang sudah ada untuk device dan PIN tertentu.
     *
     * @param int          $deviceId ID device
     * @param list<string> $pins     PIN yang muncul pada payload
     *
     * @return array<string, array{id: int, employee_id: int|null}> peta PIN => baris lama
     */
    private function findExisting(int $deviceId, array $pins): array
    {
        if ($pins === []) {
            return [];
        }

        $rows = $this->db->table('device_users')
            ->select('id, pin, employee_id')
            ->where('device_id', $deviceId)
            ->whereIn('pin', $pins)
            ->get()
            ->getResultArray();

        $map = [];

        foreach ($rows as $row) {
            $map[(string) $row['pin']] = [
                'id'          => (int) $row['id'],
                'employee_id' => $row['employee_id'] === null ? null : (int) $row['employee_id'],
            ];
        }

        return $map;
    }

    /**
     * Menyusun query dasar daftar pengguna mesin beserta relasinya.
     *
     * @return BaseBuilder<BaseConnection<mixed, mixed>> builder terpilih kolom daftar
     */
    private function listBuilder(): BaseBuilder
    {
        return $this->db->table('device_users du')
            ->select(self::LIST_COLUMNS, false)
            ->join('devices d', 'd.id = du.device_id', 'inner')
            ->join('employees e', 'e.id = du.employee_id', 'left');
    }

    /**
     * Menerapkan pencarian, filter mesin, dan status pemetaan pada query.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder  query daftar
     * @param string                                    $search   kata kunci, atau string kosong
     * @param int                                       $deviceId ID device, atau 0 untuk semua
     * @param string                                    $mapping  `mapped`, `unmapped`, atau string kosong
     */
    private function applyFilters(
        BaseBuilder $builder,
        string $search,
        int $deviceId,
        string $mapping,
    ): void {
        $keyword = trim($search);

        if ($keyword !== '') {
            $builder->groupStart()
                ->like('du.pin', $keyword)
                ->orLike('du.name', $keyword)
                ->orLike('d.name', $keyword)
                ->orLike('d.serial_number', $keyword)
                ->orLike('e.name', $keyword)
                ->orLike('e.employee_no', $keyword)
                ->groupEnd();
        }

        if ($deviceId > 0) {
            $builder->where('du.device_id', $deviceId);
        }

        if ($mapping === 'mapped') {
            $builder->where('du.employee_id IS NOT NULL', null, false);
        }

        if ($mapping === 'unmapped') {
            $builder->where('du.employee_id IS NULL', null, false);
        }
    }

    /**
     * Menentukan ID pegawai yang disimpan: pertahankan pemetaan lama bila ada.
     *
     * @param string                                              $pin         PIN mesin
     * @param array<string, array{id: int, employee_id: int|null}> $existing   baris lama per PIN
     * @param array<string, int>                                  $employeeIds peta PIN => ID pegawai
     *
     * @return int|null ID pegawai, atau null bila belum dipetakan
     */
    private function resolveEmployeeId(string $pin, array $existing, array $employeeIds): ?int
    {
        $current = $existing[$pin]['employee_id'] ?? null;

        return $current ?? $employeeIds[$pin] ?? null;
    }

    /**
     * Menggabungkan baris dengan PIN sama; nilai terakhir menang.
     *
     * @param list<DeviceUserRecord> $records record hasil parsing
     *
     * @return array<string, DeviceUserRecord> peta PIN => record
     */
    private function dedupeByPin(array $records): array
    {
        $map = [];

        foreach ($records as $record) {
            $map[$record->pin] = $record;
        }

        return $map;
    }
}
