<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Akses data Attendance Report dari tabel `attendance_daily`.
 *
 * Layer: Repository. Query hanya membaca dan selalu ter-bind lewat Query
 * Builder. Filter departemen diterapkan di sini agar pembatasan supervisor
 * tidak bergantung pada tampilan; pengurutan dan paginasi dilakukan database
 * supaya satu periode tetap ringan walau berisi ribuan baris.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.2 dan 7.4.
 */
final class AttendanceReportRepository
{
    /**
     * Nama hari libur yang berlaku untuk pegawai pada tanggal kerja.
     *
     * Hari libur departemen dipilih lebih dulu, lalu hari libur global. Bentuk
     * subquery dipakai agar unique key `(holiday_date, scope_key)` yang
     * memungkinkan dua baris libur pada tanggal yang sama tidak menggandakan
     * baris laporan.
     */
    private const HOLIDAY_NAME = 'COALESCE('
        . '(SELECT h.name FROM holidays h WHERE h.holiday_date = a.work_date '
        . 'AND h.department_id = e.department_id LIMIT 1), '
        . '(SELECT h.name FROM holidays h WHERE h.holiday_date = a.work_date '
        . 'AND h.department_id IS NULL LIMIT 1)'
        . ')';

    /** Kolom laporan beserta relasi pegawai, departemen, shift, dan exception. */
    private const REPORT_COLUMNS = 'a.id, a.employee_id, a.work_date, a.shift_start, a.shift_end, '
        . 'a.first_in, a.last_out, a.punch_count, a.status, a.late_minutes, a.early_leave_minutes, '
        . 'a.work_minutes, a.overtime_minutes, a.is_manual_override, a.is_locked, '
        . 'e.employee_no, e.name AS employee_name, d.code AS department_code, '
        . 'd.name AS department_name, s.code AS shift_code, et.code AS exception_type_code, '
        . 'et.name AS exception_name, ' . self::HOLIDAY_NAME . ' AS holiday_name';

    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah baris kehadiran pada periode sesuai filter.
     *
     * Query hitung hanya menyertakan tabel yang diperlukan filter sehingga
     * tidak membebani database dengan join tampilan.
     *
     * @param string      $start        tanggal awal periode `Y-m-d`
     * @param string      $end          tanggal akhir periode `Y-m-d`
     * @param int|null    $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     * @param list<int>   $employeeIds  daftar ID pegawai, atau kosong untuk semua
     * @param string|null $status       status kehadiran, atau null untuk semua
     *
     * @return int jumlah baris yang cocok
     */
    public function count(
        string $start,
        string $end,
        ?int $departmentId,
        array $employeeIds,
        ?string $status,
    ): int {
        $builder = $this->baseQuery()
            ->select('a.id');

        $this->applyFilters($builder, $start, $end, $departmentId, $employeeIds, $status);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman baris Attendance Report.
     *
     * @param string      $start        tanggal awal periode `Y-m-d`
     * @param string      $end          tanggal akhir periode `Y-m-d`
     * @param int|null    $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     * @param list<int>   $employeeIds  daftar ID pegawai, atau kosong untuk semua
     * @param string|null $status       status kehadiran, atau null untuk semua
     * @param int         $limit        jumlah baris maksimum
     * @param int         $offset       jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris laporan terurut tanggal lalu nama pegawai
     */
    public function findPage(
        string $start,
        string $end,
        ?int $departmentId,
        array $employeeIds,
        ?string $status,
        int $limit,
        int $offset,
    ): array {
        $builder = $this->baseQuery()
            ->select(self::REPORT_COLUMNS, false)
            ->join('departments d', 'd.id = e.department_id', 'left')
            ->join('shifts s', 's.id = a.shift_id', 'left')
            ->join('exception_types et', 'et.id = a.exception_type_id', 'left');

        $this->applyFilters($builder, $start, $end, $departmentId, $employeeIds, $status);

        $rows = $builder
            ->orderBy('a.work_date', 'ASC')
            ->orderBy('e.name', 'ASC')
            ->orderBy('e.employee_no', 'ASC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengalirkan seluruh baris Attendance Report pada periode sesuai filter.
     *
     * Dipakai export CSV agar tidak memuat seluruh hasil ke memori. Setiap
     * potongan memakai query yang sama dengan halaman laporan sehingga urutan
     * baris CSV tetap konsisten.
     *
     * @param string      $start        tanggal awal periode `Y-m-d`
     * @param string      $end          tanggal akhir periode `Y-m-d`
     * @param int|null    $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     * @param list<int>   $employeeIds  daftar ID pegawai, atau kosong untuk semua
     * @param string|null $status       status kehadiran, atau null untuk semua
     * @param int         $batchSize    jumlah baris per potongan (minimal 1)
     *
     * @return iterable<int, array<string, mixed>> baris laporan satu per satu
     */
    public function iterate(
        string $start,
        string $end,
        ?int $departmentId,
        array $employeeIds,
        ?string $status,
        int $batchSize = 1000,
    ): iterable {
        $batchSize = max(1, $batchSize);
        $offset    = 0;

        do {
            $rows = $this->findPage(
                $start,
                $end,
                $departmentId,
                $employeeIds,
                $status,
                $batchSize,
                $offset,
            );
            $fetched = count($rows);

            foreach ($rows as $row) {
                yield $row;
            }

            $offset += $fetched;
        } while ($fetched === $batchSize);
    }

    /**
     * Menyusun query dasar baris kehadiran beserta pegawainya.
     *
     * @return BaseBuilder<BaseConnection<mixed, mixed>> query dasar
     */
    private function baseQuery(): BaseBuilder
    {
        return $this->db->table('attendance_daily a')
            ->join('employees e', 'e.id = a.employee_id');
    }

    /**
     * Menerapkan filter periode, departemen, pegawai, dan status.
     *
     * Departemen `0` tetap dipakai sebagai filter sehingga supervisor tanpa
     * departemen tidak pernah menerima seluruh data.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder      query builder
     * @param string                                    $start        tanggal awal `Y-m-d`
     * @param string                                    $end          tanggal akhir `Y-m-d`
     * @param int|null                                  $departmentId ID departemen, null untuk semua
     * @param list<int>                                 $employeeIds  daftar ID pegawai, atau kosong
     * @param string|null                               $status       status, atau null
     */
    private function applyFilters(
        BaseBuilder $builder,
        string $start,
        string $end,
        ?int $departmentId,
        array $employeeIds,
        ?string $status,
    ): void {
        $builder
            ->where('a.work_date >=', $start)
            ->where('a.work_date <=', $end);

        if ($departmentId !== null) {
            $builder->where('e.department_id', $departmentId);
        }

        if ($employeeIds !== []) {
            $builder->whereIn('a.employee_id', $employeeIds);
        }

        if ($status !== null && $status !== '') {
            $builder->where('a.status', $status);
        }
    }
}
