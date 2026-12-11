<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use RuntimeException;
use Throwable;

/**
 * Akses data pola jadwal mingguan/rotasi beserta komposisi harinya.
 *
 * Layer: Repository. Seluruh query memakai Query Builder ter-bind. Service di
 * atasnya mengurus validasi tanggal, pegawai, siklus, shift, tumpang tindih,
 * serta penulisan `schedules` oleh generator.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-2 dan docs/DATABASE.md.
 */
final class SchedulePatternRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah pola yang cocok dengan pencarian dan departemen.
     *
     * @param string   $search       kata kunci nomor pegawai atau nama, atau string kosong
     * @param int|null $departmentId ID departemen, atau null untuk semua
     *
     * @return int jumlah pola
     */
    public function countAll(string $search, ?int $departmentId): int
    {
        $builder = $this->db->table('schedule_patterns p')
            ->join('employees e', 'e.id = p.employee_id');

        $this->applyFilters($builder, $search, $departmentId);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman pola terurut nama pegawai lalu tanggal mulai.
     *
     * @param string   $search       kata kunci nomor pegawai atau nama, atau string kosong
     * @param int|null $departmentId ID departemen, atau null untuk semua
     * @param int      $limit        jumlah baris maksimum
     * @param int      $offset       jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris pola beserta data pegawai/departemen
     */
    public function findPage(string $search, ?int $departmentId, int $limit, int $offset): array
    {
        $builder = $this->db->table('schedule_patterns p')
            ->select(
                'p.id, p.employee_id, p.effective_from, p.effective_to, p.cycle_days, '
                . 'p.created_at, p.updated_at, e.employee_no, e.name AS employee_name, '
                . 'e.status AS employee_status, d.code AS department_code, d.name AS department_name',
                false,
            )
            ->join('employees e', 'e.id = p.employee_id')
            ->join('departments d', 'd.id = e.department_id', 'left');

        $this->applyFilters($builder, $search, $departmentId);

        $rows = $builder
            ->orderBy('e.name', 'ASC')
            ->orderBy('e.employee_no', 'ASC')
            ->orderBy('p.effective_from', 'DESC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mencari satu pola berdasarkan ID.
     *
     * @param int $id ID pola
     *
     * @return array<string, mixed>|null baris pola beserta data pegawai, atau null
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->table('schedule_patterns p')
            ->select(
                'p.id, p.employee_id, p.effective_from, p.effective_to, p.cycle_days, '
                . 'p.created_at, p.updated_at, e.employee_no, e.name AS employee_name, '
                . 'e.status AS employee_status, d.code AS department_code, d.name AS department_name',
                false,
            )
            ->join('employees e', 'e.id = p.employee_id')
            ->join('departments d', 'd.id = e.department_id', 'left')
            ->where('p.id', $id)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mengambil komposisi shift satu pola sebagai peta indeks hari.
     *
     * @param int $patternId ID pola
     *
     * @return array<int, int|null> peta indeks hari ke ID shift (null = OFF)
     */
    public function findDayMap(int $patternId): array
    {
        $maps = $this->findDayMaps([$patternId]);

        return $maps[$patternId] ?? [];
    }

    /**
     * Mengambil komposisi shift beberapa pola sekaligus.
     *
     * @param list<int> $patternIds ID pola yang diambil
     *
     * @return array<int, array<int, int|null>> peta ID pola ke peta indeks hari
     */
    public function findDayMaps(array $patternIds): array
    {
        if ($patternIds === []) {
            return [];
        }

        $rows = $this->db->table('schedule_pattern_days')
            ->select('pattern_id, day_index, shift_id')
            ->whereIn('pattern_id', $patternIds)
            ->orderBy('pattern_id', 'ASC')
            ->orderBy('day_index', 'ASC')
            ->get()
            ->getResultArray();
        $maps = [];

        foreach ($rows as $row) {
            $maps[(int) $row['pattern_id']][(int) $row['day_index']] =
                $row['shift_id'] === null ? null : (int) $row['shift_id'];
        }

        return $maps;
    }

    /**
     * Mengambil pegawai aktif untuk pilihan pada formulir pola.
     *
     * @return list<array<string, mixed>> baris `id`, `employee_no`, `name`, departemen
     */
    public function findEmployeeOptions(): array
    {
        $rows = $this->db->table('employees e')
            ->select(
                'e.id, e.employee_no, e.name, d.code AS department_code, d.name AS department_name',
                false,
            )
            ->join('departments d', 'd.id = e.department_id', 'left')
            ->where('e.status', 'active')
            ->orderBy('d.name', 'ASC')
            ->orderBy('e.name', 'ASC')
            ->orderBy('e.employee_no', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil seluruh shift untuk pilihan komposisi pola.
     *
     * Shift nonaktif tetap ditampilkan agar pola lama masih dapat diubah tanpa
     * kehilangan referensi shift yang sudah tidak aktif.
     *
     * @return list<array<string, mixed>> baris `id`, `code`, `name`, `is_active`
     */
    public function findShiftOptions(): array
    {
        $rows = $this->db->table('shifts')
            ->select('id, code, name, start_time, end_time, is_active')
            ->orderBy('is_active', 'DESC')
            ->orderBy('start_time', 'ASC')
            ->orderBy('code', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil departemen untuk filter daftar pola.
     *
     * @return list<array<string, mixed>> baris `id`, `code`, `name`
     */
    public function findDepartmentOptions(): array
    {
        $rows = $this->db->table('departments')
            ->select('id, code, name')
            ->orderBy('name', 'ASC')
            ->orderBy('code', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Memeriksa keberadaan pegawai dan status aktifnya.
     *
     * @param int $employeeId ID pegawai
     *
     * @return array{id: int, status: string}|null status pegawai, atau null bila tidak ada
     */
    public function findEmployeeState(int $employeeId): ?array
    {
        $row = $this->db->table('employees')
            ->select('id, status')
            ->where('id', $employeeId)
            ->get(1)
            ->getRowArray();

        if ($row === null) {
            return null;
        }

        return [
            'id'     => (int) $row['id'],
            'status' => (string) $row['status'],
        ];
    }

    /**
     * Memeriksa keberadaan shift tanpa memandang status aktif.
     *
     * @param int $shiftId ID shift
     *
     * @return bool true bila shift ada
     */
    public function shiftExists(int $shiftId): bool
    {
        return $this->db->table('shifts')->where('id', $shiftId)->countAllResults() > 0;
    }

    /**
     * Memeriksa apakah rentang pola bertumpang tindih dengan pola lain pegawai yang sama.
     *
     * @param int         $employeeId  ID pegawai
     * @param string      $from        tanggal mulai `Y-m-d`
     * @param string|null $to          tanggal selesai `Y-m-d`, atau null untuk tanpa batas
     * @param int|null    $excludeId   ID pola yang sedang diubah, atau null saat membuat baru
     *
     * @return bool true bila ada pola lain yang beririsan
     */
    public function hasOverlap(int $employeeId, string $from, ?string $to, ?int $excludeId = null): bool
    {
        $builder = $this->db->table('schedule_patterns')
            ->where('employee_id', $employeeId)
            ->groupStart()
            ->where('effective_to', null)
            ->orWhere('effective_to >=', $from)
            ->groupEnd();

        if ($to !== null) {
            $builder->where('effective_from <=', $to);
        }

        if ($excludeId !== null) {
            $builder->where('id !=', $excludeId);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * Menyimpan pola baru beserta komposisi harinya dalam satu transaksi.
     *
     * @param array<string, mixed> $pattern kolom `schedule_patterns`
     * @param array<int, int|null> $days    peta indeks hari ke ID shift
     *
     * @return int ID pola baru
     *
     * @throws Throwable bila penyimpanan gagal dan transaksi dibatalkan
     */
    public function insertWithDays(array $pattern, array $days): int
    {
        $this->db->transBegin();

        try {
            $this->db->table('schedule_patterns')->insert($pattern);
            $patternId = (int) $this->db->insertID();

            $this->insertDays($patternId, $days, $pattern['created_at']);

            $this->db->transCommit();

            return $patternId;
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    /**
     * Memperbarui pola dan mengganti seluruh komposisi harinya dalam satu transaksi.
     *
     * @param int                  $id      ID pola
     * @param array<string, mixed> $pattern kolom `schedule_patterns` yang berubah
     * @param array<int, int|null> $days    peta indeks hari ke ID shift
     *
     * @throws Throwable bila penyimpanan gagal dan transaksi dibatalkan
     */
    public function updateWithDays(int $id, array $pattern, array $days): void
    {
        $this->db->transBegin();

        try {
            $this->db->table('schedule_patterns')->where('id', $id)->update($pattern);
            $this->db->table('schedule_pattern_days')->where('pattern_id', $id)->delete();
            $this->insertDays($id, $days, $pattern['updated_at']);

            $this->db->transCommit();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    /**
     * Menghapus pola; komposisi harinya ikut terhapus melalui foreign key CASCADE.
     *
     * @param int $id ID pola
     */
    public function delete(int $id): void
    {
        $this->db->table('schedule_patterns')->where('id', $id)->delete();
    }

    /**
     * Mengambil pola aktif yang beririsan dengan rentang tanggal generate.
     *
     * @param string   $from         tanggal awal `Y-m-d`
     * @param string   $to           tanggal akhir `Y-m-d`
     * @param int|null $patternId    ID pola tertentu, atau null untuk semua
     * @param int|null $departmentId ID departemen, atau null untuk semua
     * @param int|null $employeeId   ID pegawai tertentu, atau null untuk semua
     *
     * @return list<array<string, mixed>> baris pola beserta data masa kerja pegawai
     */
    public function findForGeneration(
        string $from,
        string $to,
        ?int $patternId = null,
        ?int $departmentId = null,
        ?int $employeeId = null,
    ): array {
        $builder = $this->db->table('schedule_patterns p')
            ->select(
                'p.id, p.employee_id, p.effective_from, p.effective_to, p.cycle_days, '
                . 'e.join_date, e.resign_date',
                false,
            )
            ->join('employees e', 'e.id = p.employee_id')
            ->where('e.status', 'active')
            ->where('p.effective_from <=', $to)
            ->groupStart()
            ->where('p.effective_to', null)
            ->orWhere('p.effective_to >=', $from)
            ->groupEnd();

        if ($patternId !== null) {
            $builder->where('p.id', $patternId);
        }

        if ($departmentId !== null) {
            $builder->where('e.department_id', $departmentId);
        }

        if ($employeeId !== null) {
            $builder->where('p.employee_id', $employeeId);
        }

        $rows = $builder
            ->orderBy('p.employee_id', 'ASC')
            ->orderBy('p.effective_from', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Menyimpan komposisi hari satu pola.
     *
     * @param int                  $patternId ID pola
     * @param array<int, int|null> $days      peta indeks hari ke ID shift
     * @param string               $timestamp waktu pembuatan format `Y-m-d H:i:s`
     *
     * @throws RuntimeException bila penyimpanan batch gagal
     */
    private function insertDays(int $patternId, array $days, string $timestamp): void
    {
        $rows = [];

        foreach ($days as $dayIndex => $shiftId) {
            $rows[] = [
                'pattern_id' => $patternId,
                'day_index'  => $dayIndex,
                'shift_id'   => $shiftId,
                'created_at' => $timestamp,
                'updated_at' => null,
            ];
        }

        if ($rows === []) {
            return;
        }

        $saved = $this->db->table('schedule_pattern_days')->insertBatch($rows);

        if ($saved === false) {
            throw new RuntimeException('Gagal menyimpan komposisi hari pola jadwal.');
        }
    }

    /**
     * Menambahkan filter pencarian dan departemen pada query pola.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder      query pola
     * @param string                                    $search       kata kunci, atau string kosong
     * @param int|null                                  $departmentId ID departemen, atau null
     */
    private function applyFilters(BaseBuilder $builder, string $search, ?int $departmentId): void
    {
        $keyword = trim($search);

        if ($keyword !== '') {
            $builder->groupStart()
                ->like('e.employee_no', $keyword)
                ->orLike('e.name', $keyword)
                ->groupEnd();
        }

        if ($departmentId !== null) {
            $builder->where('e.department_id', $departmentId);
        }
    }
}
