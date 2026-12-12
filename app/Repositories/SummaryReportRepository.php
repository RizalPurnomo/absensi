<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Domain\Attendance\AttendanceStatus;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Akses data Summary Report payroll dari tabel `attendance_daily`.
 *
 * Layer: Repository. Seluruh metrik dihitung dengan agregasi SQL (`SUM` dan
 * `GROUP BY`), bukan loop PHP, agar satu periode tetap cepat untuk ratusan
 * pegawai. Filter departemen diterapkan di sini sehingga pembatasan supervisor
 * tidak bergantung pada tampilan.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §7 dan docs/UI_REPORTS.md §7.4.
 */
final class SummaryReportRepository
{
    /** Kode jenis exception untuk kolom Sakit. */
    private const CODE_SICK = 'SAKIT';

    /** Kode jenis exception untuk kolom Izin. */
    private const CODE_PERMISSION = 'IZIN';

    /** Kode jenis exception untuk kolom Cuti. */
    private const CODE_LEAVE = 'CUTI';

    /** Kode jenis exception untuk kolom Dinas Luar. */
    private const CODE_DUTY = 'DINAS';

    /** Identitas pegawai beserta departemennya untuk baris laporan. */
    private const EMPLOYEE_COLUMNS = 'e.id AS employee_id, e.employee_no, e.name AS employee_name, '
        . 'd.id AS department_id, d.code AS department_code, d.name AS department_name';

    /** Identitas departemen untuk baris subtotal. */
    private const DEPARTMENT_COLUMNS = 'd.id AS department_id, d.code AS department_code, '
        . 'd.name AS department_name';

    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Mengambil rekap satu pegawai per departemen pada rentang tanggal.
     *
     * @param string   $start        tanggal awal periode `Y-m-d`
     * @param string   $end          tanggal akhir periode `Y-m-d`
     * @param int|null $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     *
     * @return list<array<string, mixed>> baris metrik per pegawai terurut departemen lalu nama
     */
    public function findEmployeeSummaries(string $start, string $end, ?int $departmentId): array
    {
        $rows = $this->employeeQuery($start, $end, $departmentId)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil satu potongan rekap pegawai untuk export CSV.
     *
     * @param string   $start        tanggal awal periode `Y-m-d`
     * @param string   $end          tanggal akhir periode `Y-m-d`
     * @param int|null $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     * @param int      $limit        jumlah baris maksimum
     * @param int      $offset       jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris metrik per pegawai
     */
    public function findEmployeeSummariesPage(
        string $start,
        string $end,
        ?int $departmentId,
        int $limit,
        int $offset,
    ): array {
        $rows = $this->employeeQuery($start, $end, $departmentId)
            ->limit(max(1, $limit), max(0, $offset))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengalirkan rekap pegawai per potongan untuk export CSV.
     *
     * Hanya satu potongan baris yang berada di memori pada satu waktu, dan
     * urutannya sama dengan halaman laporan (departemen lalu nama pegawai).
     *
     * @param string   $start        tanggal awal periode `Y-m-d`
     * @param string   $end          tanggal akhir periode `Y-m-d`
     * @param int|null $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     * @param int      $batchSize    jumlah baris per potongan (minimal 1)
     *
     * @return iterable<int, array<string, mixed>> baris metrik satu per satu
     */
    public function iterateEmployeeSummaries(
        string $start,
        string $end,
        ?int $departmentId,
        int $batchSize = 1000,
    ): iterable {
        $batchSize = max(1, $batchSize);
        $offset    = 0;

        do {
            $rows = $this->findEmployeeSummariesPage(
                $start,
                $end,
                $departmentId,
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
     * Menyusun query rekap pegawai beserta filter dan urutannya.
     *
     * @param string   $start        tanggal awal periode `Y-m-d`
     * @param string   $end          tanggal akhir periode `Y-m-d`
     * @param int|null $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     *
     * @return BaseBuilder<BaseConnection<mixed, mixed>> query rekap pegawai
     */
    private function employeeQuery(string $start, string $end, ?int $departmentId): BaseBuilder
    {
        $builder = $this->baseQuery()
            ->select(self::EMPLOYEE_COLUMNS, false)
            ->select($this->metricColumns(), false)
            ->groupBy(['e.id', 'e.employee_no', 'e.name', 'd.id', 'd.code', 'd.name'])
            ->orderBy('d.name', 'ASC')
            ->orderBy('e.name', 'ASC')
            ->orderBy('e.employee_no', 'ASC');

        $this->applyFilters($builder, $start, $end, $departmentId);

        return $builder;
    }

    /**
     * Mengambil subtotal metrik per departemen pada rentang tanggal.
     *
     * Query terpisah dipakai agar subtotal tetap dihitung database dan tidak
     * bergantung pada pembacaan baris pegawai di PHP.
     *
     * @param string   $start        tanggal awal periode `Y-m-d`
     * @param string   $end          tanggal akhir periode `Y-m-d`
     * @param int|null $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     *
     * @return list<array<string, mixed>> metrik per departemen terurut nama departemen
     */
    public function findDepartmentSubtotals(string $start, string $end, ?int $departmentId): array
    {
        $builder = $this->baseQuery()
            ->select(self::DEPARTMENT_COLUMNS, false)
            ->select($this->metricColumns(), false)
            ->groupBy(['d.id', 'd.code', 'd.name'])
            ->orderBy('d.name', 'ASC');

        $this->applyFilters($builder, $start, $end, $departmentId);

        $rows = $builder->get()->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Menyusun query dasar kehadiran beserta pegawai, departemen, dan exception.
     *
     * @return BaseBuilder<BaseConnection<mixed, mixed>> query dasar
     */
    private function baseQuery(): BaseBuilder
    {
        return $this->db->table('attendance_daily a')
            ->join('employees e', 'e.id = a.employee_id')
            ->join('departments d', 'd.id = e.department_id', 'left')
            ->join('exception_types et', 'et.id = a.exception_type_id', 'left');
    }

    /**
     * Menerapkan filter periode dan departemen.
     *
     * Departemen `0` tetap dipakai sebagai filter sehingga supervisor tanpa
     * departemen tidak pernah menerima seluruh data.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder      query builder
     * @param string                                    $start        tanggal awal `Y-m-d`
     * @param string                                    $end          tanggal akhir `Y-m-d`
     * @param int|null                                  $departmentId ID departemen, null untuk semua
     */
    private function applyFilters(
        BaseBuilder $builder,
        string $start,
        string $end,
        ?int $departmentId,
    ): void {
        $builder
            ->where('a.work_date >=', $start)
            ->where('a.work_date <=', $end);

        if ($departmentId !== null) {
            $builder->where('e.department_id', $departmentId);
        }
    }

    /**
     * Menyusun ekspresi agregasi seluruh kolom Summary Report.
     *
     * Nilai status diambil dari enum agar kode status tidak berupa string
     * ajaib; seluruh ekspresi hanya berisi konstanta internal sehingga aman
     * dikirim sebagai bagian `SELECT` tanpa input pengguna.
     *
     * @return string daftar ekspresi `SUM(...) AS alias`
     */
    private function metricColumns(): string
    {
        $status = static fn (AttendanceStatus $case): string => "'" . $case->value . "'";
        $code   = static fn (string $value): string => "'" . $value . "'";

        return 'SUM(CASE WHEN a.status = ' . $status(AttendanceStatus::Present)
            . ' THEN 1 ELSE 0 END) AS present_days, '
            . 'SUM(CASE WHEN a.status = ' . $status(AttendanceStatus::Absent)
            . ' THEN 1 ELSE 0 END) AS absent_days, '
            . 'SUM(CASE WHEN a.status = ' . $status(AttendanceStatus::Incomplete)
            . ' OR a.status = ' . $status(AttendanceStatus::Pending)
            . ' THEN 1 ELSE 0 END) AS correction_days, '
            . 'SUM(CASE WHEN a.status = ' . $status(AttendanceStatus::Holiday)
            . ' OR a.status = ' . $status(AttendanceStatus::DayOff)
            . ' THEN 0 ELSE 1 END) AS scheduled_days, '
            . 'SUM(CASE WHEN a.late_minutes > 0 THEN 1 ELSE 0 END) AS late_days, '
            . 'SUM(a.late_minutes) AS late_minutes, '
            . 'SUM(CASE WHEN a.status = ' . $status(AttendanceStatus::Exception)
            . ' AND et.code = ' . $code(self::CODE_SICK) . ' THEN 1 ELSE 0 END) AS sick_days, '
            . 'SUM(CASE WHEN a.status = ' . $status(AttendanceStatus::Exception)
            . ' AND et.code = ' . $code(self::CODE_PERMISSION) . ' THEN 1 ELSE 0 END) AS permission_days, '
            . 'SUM(CASE WHEN a.status = ' . $status(AttendanceStatus::Exception)
            . ' AND et.code = ' . $code(self::CODE_LEAVE) . ' THEN 1 ELSE 0 END) AS leave_days, '
            . 'SUM(CASE WHEN a.status = ' . $status(AttendanceStatus::Exception)
            . ' AND et.code = ' . $code(self::CODE_DUTY) . ' THEN 1 ELSE 0 END) AS duty_days, '
            . 'SUM(a.work_minutes) AS work_minutes, '
            . 'SUM(a.overtime_minutes) AS overtime_minutes';
    }
}
