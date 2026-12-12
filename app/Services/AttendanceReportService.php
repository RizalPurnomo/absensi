<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Attendance\AttendanceStatus;
use App\Domain\Attendance\PeriodRange;
use App\Domain\Report\AttendanceDescription;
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
     * @param string|null       $periodStart  tanggal awal `Y-m-d`, atau null
     * @param string|null       $periodEnd    tanggal akhir `Y-m-d`, atau null
     * @param int|null          $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     * @param int|null          $employeeId   ID pegawai, atau null untuk semua
     * @param string|null       $status       status kehadiran, atau null untuk semua
     * @param int               $page         halaman yang diminta (mulai 1)
     * @param int               $perPage      jumlah baris per halaman
     * @param DateTimeImmutable $now          waktu aplikasi untuk periode bawaan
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
        ?int $employeeId,
        ?string $status,
        int $page,
        int $perPage,
        DateTimeImmutable $now,
    ): array {
        $period             = $this->normalizePeriod($periodStart, $periodEnd, $now);
        $selectedEmployeeId = $employeeId !== null && $employeeId > 0 ? $employeeId : null;
        $selectedStatus     = $this->normalizeStatus($status);
        $perPage            = max(1, $perPage);
        $total              = $this->reports->count(
            $period['range']->start(),
            $period['range']->end(),
            $departmentId,
            $selectedEmployeeId,
            $selectedStatus,
        );
        $pageCount          = max(1, (int) ceil($total / $perPage));
        $page               = min(max(1, $page), $pageCount);
        $rows               = $this->reports->findPage(
            $period['range']->start(),
            $period['range']->end(),
            $departmentId,
            $selectedEmployeeId,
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
            'employeeId'     => $selectedEmployeeId,
            'status'         => $selectedStatus,
            'departments'    => $this->departments->findAll(),
            'employees'      => $this->employees->findOptions($departmentId),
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
