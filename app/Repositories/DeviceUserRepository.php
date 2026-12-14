<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Libraries\Adms\DeviceUserRecord;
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

    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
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
                    'push_status'   => 'none',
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
