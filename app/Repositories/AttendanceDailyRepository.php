<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use RuntimeException;

/**
 * Akses data hasil kalkulasi harian pada tabel `attendance_daily`.
 *
 * Layer: Repository. Penulisan dilakukan dengan membaca baris yang ada lebih
 * dulu di dalam transaksi worker agar baris terkunci atau hasil override manual
 * tidak pernah tertimpa proses otomatis (BUSINESS_RULES bagian 3 butir 1).
 */
final class AttendanceDailyRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menyimpan hasil kalkulasi satu pasangan pegawai-tanggal.
     *
     * Baris yang sudah ada dibaca dengan `FOR UPDATE` agar keputusan
     * "boleh ditimpa atau tidak" tetap konsisten di dalam transaksi worker.
     * Baris dengan `is_locked = 1` atau `is_manual_override = 1` dilewati tanpa
     * diubah.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 3 butir 1 dan bagian 5.
     *
     * @param int                    $employeeId ID pegawai
     * @param string                 $workDate   tanggal kerja `Y-m-d`
     * @param array<string, mixed>   $values     kolom hasil kalkulasi tanpa identitas dan timestamp
     * @param DateTimeImmutable      $now        waktu kalkulasi
     *
     * @return bool true bila baris ditulis, false bila dilewati karena terkunci/override
     *
     * @throws RuntimeException bila pembacaan atau penulisan gagal
     */
    public function save(int $employeeId, string $workDate, array $values, DateTimeImmutable $now): bool
    {
        $existing = $this->findForUpdate($employeeId, $workDate);

        if ($existing !== null && $this->isProtected($existing)) {
            return false;
        }

        if ($existing !== null) {
            $values['updated_at'] = $now->format('Y-m-d H:i:s');
            $this->db->table('attendance_daily')
                ->where('id', (int) $existing['id'])
                ->update($values);

            return true;
        }

        $values['employee_id'] = $employeeId;
        $values['work_date']   = $workDate;
        $values['created_at']  = $now->format('Y-m-d H:i:s');
        $values['updated_at']  = $now->format('Y-m-d H:i:s');

        $this->db->table('attendance_daily')->insert($values);

        return true;
    }

    /**
     * Membaca baris hasil kalkulasi yang sudah ada dan mengunci barisnya.
     *
     * @param int    $employeeId ID pegawai
     * @param string $workDate   tanggal kerja `Y-m-d`
     *
     * @return array<string, mixed>|null baris `id`, `is_locked`, `is_manual_override`, atau null
     *
     * @throws RuntimeException bila query gagal
     */
    private function findForUpdate(int $employeeId, string $workDate): ?array
    {
        $query = $this->db->query(
            'SELECT id, is_locked, is_manual_override FROM attendance_daily '
            . 'WHERE employee_id = ? AND work_date = ? FOR UPDATE',
            [$employeeId, $workDate],
        );

        if ($query === false) {
            throw new RuntimeException('Gagal membaca baris attendance_daily.');
        }

        $row = $query->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Memeriksa apakah baris dilindungi dari proses otomatis.
     *
     * @param array<string, mixed> $row baris hasil `findForUpdate()`
     *
     * @return bool true bila baris terkunci atau hasil override manual
     */
    private function isProtected(array $row): bool
    {
        return (int) $row['is_locked'] === 1 || (int) $row['is_manual_override'] === 1;
    }
}
