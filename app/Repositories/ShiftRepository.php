<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Akses data shift kerja, pemakaian shift, dan jadwal yang terpengaruh.
 *
 * Layer: Repository. Seluruh query memakai Query Builder ter-bind. Service di
 * atasnya mengurus validasi jam, keunikan kode, aturan hapus, dan antrian
 * hitung ulang.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-4 dan docs/DATABASE.md.
 */
final class ShiftRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah shift yang cocok dengan pencarian dan filter status.
     *
     * @param string $search kata kunci kode/nama, atau string kosong
     * @param string $status `active`, `inactive`, atau string kosong untuk semua
     *
     * @return int jumlah shift
     */
    public function countAll(string $search, string $status): int
    {
        $builder = $this->db->table('shifts');
        $this->applyFilters($builder, $search, $status);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman shift terurut berdasarkan nama.
     *
     * @param string $search kata kunci kode/nama, atau string kosong
     * @param string $status `active`, `inactive`, atau string kosong
     * @param int    $limit  jumlah baris maksimum
     * @param int    $offset jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris shift
     */
    public function findPage(string $search, string $status, int $limit, int $offset): array
    {
        $builder = $this->db->table('shifts')
            ->select(
                'id, code, name, color, default_days, start_time, end_time, is_overnight, '
                . 'checkin_open_before_min, checkout_close_after_min, '
                . 'late_tolerance_min, early_leave_tolerance_min, '
                . 'break_start, break_duration_min, min_work_min, '
                . 'overtime_min_min, overtime_step_min, is_active, created_at, updated_at',
            );

        $this->applyFilters($builder, $search, $status);

        $rows = $builder
            ->orderBy('name', 'ASC')
            ->orderBy('code', 'ASC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mencari satu shift berdasarkan ID.
     *
     * @param int $id ID shift
     *
     * @return array<string, mixed>|null baris shift, atau null bila tidak ada
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->table('shifts')
            ->select(
                'id, code, name, color, default_days, start_time, end_time, is_overnight, '
                . 'checkin_open_before_min, checkout_close_after_min, '
                . 'late_tolerance_min, early_leave_tolerance_min, '
                . 'break_start, break_duration_min, min_work_min, '
                . 'overtime_min_min, overtime_step_min, is_active, created_at, updated_at',
            )
            ->where('id', $id)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mengambil hari default dari seluruh shift aktif untuk pemeriksaan bentrok.
     *
     * @param int|null $excludeId ID shift yang sedang diubah, atau null
     *
     * @return list<array{id: int, default_days: string}> hari default shift aktif
     */
    public function findActiveDefaultDays(?int $excludeId = null): array
    {
        $builder = $this->db->table('shifts')
            ->select('id, default_days')
            ->where('is_active', 1)
            ->where('default_days IS NOT NULL')
            ->where('default_days !=', '');

        if ($excludeId !== null) {
            $builder->where('id !=', $excludeId);
        }

        $rows = $builder->get()->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'id'           => (int) $row['id'],
                'default_days' => (string) $row['default_days'],
            ],
            $rows,
        );
    }

    /**
     * Memeriksa apakah kode shift sudah dipakai.
     *
     * @param string   $code      kode yang diperiksa
     * @param int|null $excludeId ID shift yang sedang diubah, atau null saat membuat baru
     *
     * @return bool true bila kode sudah dipakai
     */
    public function codeExists(string $code, ?int $excludeId = null): bool
    {
        $builder = $this->db->table('shifts')->where('code', $code);

        if ($excludeId !== null) {
            $builder->where('id !=', $excludeId);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * Memeriksa apakah shift masih dipakai data lain.
     *
     * Pemakaian diperiksa pada jadwal harian, hasil kehadiran, dan pola jadwal
     * karena ketiganya memiliki foreign key ke `shifts`.
     *
     * @param int $id ID shift
     *
     * @return bool true bila shift masih dipakai
     */
    public function isInUse(int $id): bool
    {
        $tables = ['schedules', 'attendance_daily', 'schedule_pattern_days'];

        foreach ($tables as $table) {
            if ($this->db->table($table)->where('shift_id', $id)->countAllResults() > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mengambil pasangan pegawai-tanggal yang memakai shift pada masa kini/depan.
     *
     * Baris hasil kalkulasi yang terkunci tidak diantrikan ulang sesuai
     * BUSINESS_RULES bagian 5. Jadwal pada masa lalu juga dilewati karena
     * perubahan konfigurasi shift hanya memengaruhi perhitungan yang belum
     * dikunci.
     *
     * @param int    $shiftId  ID shift yang diubah
     * @param string $fromDate tanggal awal `Y-m-d` (hari ini)
     *
     * @return list<array{employee_id: int, work_date: string}> pasangan unik
     */
    public function findAffectedSchedulePairs(int $shiftId, string $fromDate): array
    {
        $rows = $this->db->table('schedules s')
            ->select('s.employee_id, s.work_date')
            ->join(
                'attendance_daily a',
                'a.employee_id = s.employee_id AND a.work_date = s.work_date',
                'left',
            )
            ->where('s.shift_id', $shiftId)
            ->where('s.work_date >=', $fromDate)
            ->groupStart()
            ->where('a.is_locked', null)
            ->orWhere('a.is_locked', 0)
            ->groupEnd()
            ->groupBy(['s.employee_id', 's.work_date'])
            ->orderBy('s.work_date', 'ASC')
            ->orderBy('s.employee_id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'employee_id' => (int) $row['employee_id'],
                'work_date'   => (string) $row['work_date'],
            ],
            $rows,
        );
    }

    /**
     * Menyimpan shift baru.
     *
     * @param array<string, mixed> $data kolom shift yang sudah tervalidasi
     *
     * @return int ID shift baru
     */
    public function insert(array $data): int
    {
        $this->db->table('shifts')->insert($data);

        return (int) $this->db->insertID();
    }

    /**
     * Memperbarui satu shift.
     *
     * @param int                  $id   ID shift
     * @param array<string, mixed> $data kolom yang diubah
     */
    public function update(int $id, array $data): void
    {
        $this->db->table('shifts')->where('id', $id)->update($data);
    }

    /**
     * Mengubah status aktif satu shift.
     *
     * @param int    $id        ID shift
     * @param bool   $isActive  true untuk mengaktifkan
     * @param string $updatedAt waktu perubahan format `Y-m-d H:i:s`
     */
    public function setActive(int $id, bool $isActive, string $updatedAt): void
    {
        $this->db->table('shifts')->where('id', $id)->update([
            'is_active'  => $isActive ? 1 : 0,
            'updated_at' => $updatedAt,
        ]);
    }

    /**
     * Menghapus satu shift.
     *
     * @param int $id ID shift
     */
    public function delete(int $id): void
    {
        $this->db->table('shifts')->where('id', $id)->delete();
    }

    /**
     * Menambahkan filter pencarian dan status pada query shift.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder query builder
     * @param string                                    $search  kata kunci, atau string kosong
     * @param string                                    $status  `active`, `inactive`, atau string kosong
     */
    private function applyFilters(BaseBuilder $builder, string $search, string $status): void
    {
        $keyword = trim($search);

        if ($keyword !== '') {
            $builder->groupStart()
                ->like('code', $keyword)
                ->orLike('name', $keyword)
                ->groupEnd();
        }

        if ($status === 'active') {
            $builder->where('is_active', 1);
        } elseif ($status === 'inactive') {
            $builder->where('is_active', 0);
        }
    }
}
