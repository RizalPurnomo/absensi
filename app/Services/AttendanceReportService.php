<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Attendance\AttendanceStatus;
use App\Domain\Attendance\PeriodRange;
use App\Domain\Report\AttendanceDescription;
use App\Domain\Report\CsvExport;
use App\Repositories\AttendanceReportRepository;
use App\Repositories\DepartmentRepository;
use App\Repositories\EmployeeRepository;
use DateTimeImmutable;

/**
 * Menyediakan data Attendance Report: filter periode, departemen, pegawai, dan
 * status dengan paginasi sisi server.
 *
 * Layer: Service. Rentang periode divalidasi lewat `PeriodRange` (maksimum 31
 * hari), filter dinormalkan, lalu setiap baris diberi kolom Keterangan turunan.
 * Pembatasan departemen supervisor sudah diterapkan pemanggil sebagai
 * `departmentId`; nilai `0` berarti tidak ada departemen yang boleh dilihat.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.4 dan docs/BUSINESS_RULES.md bagian 3.
 */
final class AttendanceReportService
{
    /** Format tanggal filter dan database. */
    public const DATE_FORMAT = 'Y-m-d';

    /**
     * @param AttendanceReportRepository $reports     baris kehadiran beserta relasi tampilan
     * @param EmployeeRepository         $employees   pilihan pegawai pada filter
     * @param DepartmentRepository       $departments pilihan departemen dan nama departemen aktif
     */
    public function __construct(
        private readonly AttendanceReportRepository $reports,
        private readonly EmployeeRepository $employees,
        private readonly DepartmentRepository $departments,
    ) {
    }

    /**
     * Mengambil satu halaman Attendance Report.
     *
     * Periode kosong memakai bulan berjalan. Periode yang tidak valid atau
     * melebihi `PeriodRange::MAX_DAYS` juga memakai bulan berjalan, tetapi
     * ditandai `periodInvalid` agar halaman menampilkan peringatan.
     *
     * Aturan bisnis: UI_REPORTS bagian 7.4 (periode wajib, maksimum 31 hari).
     *
     * @param string|null             $periodStart    tanggal awal `Y-m-d`, atau null
     * @param string|null             $periodEnd      tanggal akhir `Y-m-d`, atau null
     * @param int|null                $departmentId   ID departemen, null untuk semua, atau 0 untuk tidak ada
     * @param int|list<int|string>|null $employeeFilter ID pegawai atau daftar ID pegawai, atau null untuk semua
     * @param string|null             $status         status kehadiran, atau null untuk semua
     * @param int                     $page           halaman yang diminta (mulai 1)
     * @param int                     $perPage        jumlah baris per halaman
     * @param DateTimeImmutable       $now            waktu aplikasi untuk periode bawaan
     *
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int,
     *     page: int,
     *     perPage: int,
     *     periodStart: string,
     *     periodEnd: string,
     *     periodInvalid: bool,
     *     departmentId: int|null,
     *     departmentName: string|null,
     *     employeeId: int|null,
     *     employeeIds: list<int>,
     *     status: string,
     *     departments: list<array<string, mixed>>,
     *     employees: list<array<string, mixed>>
     * } data laporan dan filter yang sudah dinormalkan
     *
     * Contoh: periode 2026-12-01 s.d. 2026-12-31 dan status HADIR => hanya baris hadir.
     */
    public function report(
        ?string $periodStart,
        ?string $periodEnd,
        ?int $departmentId,
        int|array|null $employeeFilter,
        ?string $status,
        int $page,
        int $perPage,
        DateTimeImmutable $now,
    ): array {
        $period              = $this->normalizePeriod($periodStart, $periodEnd, $now);
        $selectedEmployeeIds = $this->normalizeEmployeeIds($employeeFilter);
        $selectedStatus      = $this->normalizeStatus($status);
        $perPage             = max(1, $perPage);
        $total               = $this->reports->count(
            $period['range']->start(),
            $period['range']->end(),
            $departmentId,
            $selectedEmployeeIds,
            $selectedStatus,
        );
        $pageCount           = max(1, (int) ceil($total / $perPage));
        $page                = min(max(1, $page), $pageCount);
        $rows                = $this->reports->findPage(
            $period['range']->start(),
            $period['range']->end(),
            $departmentId,
            $selectedEmployeeIds,
            $selectedStatus,
            $perPage,
            ($page - 1) * $perPage,
        );

        return [
            'items'          => $this->withDescriptions($rows),
            'total'          => $total,
            'page'           => $page,
            'perPage'        => $perPage,
            'periodStart'    => $period['range']->start(),
            'periodEnd'      => $period['range']->end(),
            'periodInvalid'  => $period['invalid'],
            'departmentId'   => $departmentId,
            'departmentName' => $this->departmentName($departmentId),
            'employeeId'     => $selectedEmployeeIds[0] ?? null,
            'employeeIds'    => $selectedEmployeeIds,
            'status'         => $selectedStatus,
            'departments'    => $this->departments->findAll(),
            'employees'      => $this->employees->findOptions($departmentId),
        ];
    }

    /**
     * Menyiapkan berkas CSV Attendance Report untuk seluruh baris periode.
     *
     * Periode dinormalkan dengan aturan yang sama seperti halaman laporan;
     * baris diambil per potongan sehingga hasil besar tidak ditampung sekaligus.
     * Kolom Keterangan tetap diturunkan saat export agar konsisten dengan view.
     *
     * Aturan bisnis: UI_REPORTS bagian 7.4 (Export CSV, kolom Keterangan turunan).
     *
     * @param string|null             $periodStart    tanggal awal `Y-m-d`, atau null
     * @param string|null             $periodEnd      tanggal akhir `Y-m-d`, atau null
     * @param int|null                $departmentId   ID departemen, null untuk semua, atau 0 untuk tidak ada
     * @param int|list<int|string>|null $employeeFilter ID pegawai atau daftar ID pegawai, atau null untuk semua
     * @param string|null             $status         status kehadiran, atau null untuk semua
     * @param DateTimeImmutable       $now            waktu aplikasi untuk periode bawaan
     *
     * @return CsvExport nama berkas, header, dan generator baris CSV
     */
    public function export(
        ?string $periodStart,
        ?string $periodEnd,
        ?int $departmentId,
        int|array|null $employeeFilter,
        ?string $status,
        DateTimeImmutable $now,
    ): CsvExport {
        $period              = $this->normalizePeriod($periodStart, $periodEnd, $now);
        $selectedEmployeeIds = $this->normalizeEmployeeIds($employeeFilter);
        $selectedStatus      = $this->normalizeStatus($status);
        $start               = $period['range']->start();
        $end                 = $period['range']->end();

        return new CsvExport(
            'attendance-' . $start . '_' . $end . '.csv',
            [
                'Tanggal',
                'No. Pegawai',
                'Nama',
                'Departemen',
                'Shift',
                'Jam Masuk',
                'Jam Pulang',
                'Status',
                'Keterangan',
                'Terlambat (menit)',
                'Pulang Cepat (menit)',
                'Durasi Kerja (jam:menit)',
                'Lembur (jam:menit)',
            ],
            $this->exportRows($start, $end, $departmentId, $selectedEmployeeIds, $selectedStatus),
        );
    }

    /**
     * Mengalirkan baris CSV Attendance Report satu per satu.
     *
     * @param string    $start        tanggal awal periode `Y-m-d`
     * @param string    $end          tanggal akhir periode `Y-m-d`
     * @param int|null  $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     * @param list<int> $employeeIds  daftar ID pegawai, atau kosong untuk semua
     * @param string    $status       status valid, atau string kosong untuk semua
     *
     * @return iterable<int, list<string>> baris CSV siap tulis
     */
    private function exportRows(
        string $start,
        string $end,
        ?int $departmentId,
        array $employeeIds,
        string $status,
    ): iterable {
        foreach ($this->reports->iterate($start, $end, $departmentId, $employeeIds, $status) as $row) {
            yield $this->exportRow($row);
        }
    }

    /**
     * Menormalkan filter satu atau beberapa ID pegawai menjadi list bilangan positif unik.
     *
     * @param int|list<int|string>|null $employeeFilter masukan filter pegawai
     *
     * @return list<int> daftar ID pegawai unik positif
     */
    private function normalizeEmployeeIds(int|array|null $employeeFilter): array
    {
        if (is_int($employeeFilter)) {
            return $employeeFilter > 0 ? [$employeeFilter] : [];
        }

        if (! is_array($employeeFilter)) {
            return [];
        }

        $ids = [];

        foreach ($employeeFilter as $item) {
            $id = is_int($item) ? $item : (is_string($item) && ctype_digit($item) ? (int) $item : 0);

            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Mengubah satu baris kehadiran menjadi sel CSV sesuai format tampilan.
     *
     * @param array<string, mixed> $row baris laporan dari repository
     *
     * @return list<string> sel CSV berurutan sesuai header
     */
    private function exportRow(array $row): array
    {
        $statusValue = (string) ($row['status'] ?? '');
        $statusLabel = AttendanceStatus::tryFrom($statusValue)?->label() ?? $statusValue;
        $description = AttendanceDescription::derive(
            $statusValue,
            (int) ($row['late_minutes'] ?? 0),
            (int) ($row['early_leave_minutes'] ?? 0),
            isset($row['exception_name']) ? (string) $row['exception_name'] : null,
            isset($row['holiday_name']) ? (string) $row['holiday_name'] : null,
        );

        return [
            format_date(is_string($row['work_date'] ?? null) ? $row['work_date'] : null),
            (string) ($row['employee_no'] ?? ''),
            (string) ($row['employee_name'] ?? ''),
            (string) ($row['department_name'] ?? '-'),
            (string) ($row['shift_code'] ?? '-'),
            format_time(is_string($row['first_in'] ?? null) ? $row['first_in'] : null),
            format_time(is_string($row['last_out'] ?? null) ? $row['last_out'] : null),
            $statusLabel,
            $description === '' ? '-' : $description,
            (string) (int) ($row['late_minutes'] ?? 0),
            (string) (int) ($row['early_leave_minutes'] ?? 0),
            format_duration((int) ($row['work_minutes'] ?? 0)),
            format_duration((int) ($row['overtime_minutes'] ?? 0)),
        ];
    }

    /**
     * Menormalkan periode dan menandai masukan yang tidak sah.
     *
     * @param string|null       $start tanggal awal masukan `Y-m-d`, atau null
     * @param string|null       $end   tanggal akhir masukan `Y-m-d`, atau null
     * @param DateTimeImmutable $now   waktu aplikasi untuk periode bawaan
     *
     * @return array{range: PeriodRange, invalid: bool} periode terpilih dan status validitas
     */
    private function normalizePeriod(?string $start, ?string $end, DateTimeImmutable $now): array
    {
        $startText = trim((string) $start);
        $endText   = trim((string) $end);
        $range     = PeriodRange::fromStrings($startText, $endText);

        if ($range !== null) {
            return ['range' => $range, 'invalid' => false];
        }

        return [
            'range'   => PeriodRange::forMonth($now),
            'invalid' => $startText !== '' || $endText !== '',
        ];
    }

    /**
     * Memilih status filter yang dikenal aplikasi.
     *
     * @param string|null $status nilai status dari query string, atau null
     *
     * @return string status valid, atau string kosong untuk semua status
     */
    private function normalizeStatus(?string $status): string
    {
        $value = trim((string) $status);

        return in_array($value, AttendanceStatus::values(), true) ? $value : '';
    }

    /**
     * Mengambil nama departemen efektif untuk ditampilkan pada halaman.
     *
     * @param int|null $departmentId ID departemen, null untuk semua, atau 0
     *
     * @return string|null nama departemen, atau null bila tidak ada
     */
    private function departmentName(?int $departmentId): ?string
    {
        if ($departmentId === null || $departmentId <= 0) {
            return null;
        }

        $department = $this->departments->findById($departmentId);

        return $department === null ? null : (string) $department['name'];
    }

    /**
     * Menambahkan kolom Keterangan turunan pada setiap baris laporan.
     *
     * @param list<array<string, mixed>> $rows baris mentah dari repository
     *
     * @return list<array<string, mixed>> baris beserta kunci `description`
     */
    private function withDescriptions(array $rows): array
    {
        return array_map(
            static function (array $row): array {
                $row['description'] = AttendanceDescription::derive(
                    (string) ($row['status'] ?? ''),
                    (int) ($row['late_minutes'] ?? 0),
                    (int) ($row['early_leave_minutes'] ?? 0),
                    isset($row['exception_name']) ? (string) $row['exception_name'] : null,
                    isset($row['holiday_name']) ? (string) $row['holiday_name'] : null,
                );

                return $row;
            },
            $rows,
        );
    }
}
