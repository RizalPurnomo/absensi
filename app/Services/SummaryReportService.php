<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Attendance\PeriodRange;
use App\Domain\Report\CsvExport;
use App\Repositories\DepartmentRepository;
use App\Repositories\SummaryReportRepository;
use DateTimeImmutable;

/**
 * Menyediakan data Summary Report payroll per pegawai dan subtotal departemen.
 *
 * Layer: Service. Filter bulan atau rentang periode payroll dinormalkan,
 * pembatasan departemen diteruskan ke repository, lalu baris metrik dari
 * agregasi SQL dikelompokkan per departemen. Service ini tidak menghitung
 * ulang metrik di PHP; seluruh penjumlahan sudah dilakukan database.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §7 dan docs/UI_REPORTS.md §7.4.
 */
final class SummaryReportService
{
    /** Mode filter satu bulan penuh. */
    public const MODE_MONTH = 'month';

    /** Mode filter rentang periode payroll eksplisit. */
    public const MODE_PERIOD = 'period';

    /** Format bulan pada filter dan tampilan. */
    public const MONTH_FORMAT = 'Y-m';

    /** Kunci metrik yang selalu dihasilkan repository. */
    private const METRIC_KEYS = [
        'scheduled_days',
        'present_days',
        'late_days',
        'late_minutes',
        'sick_days',
        'permission_days',
        'leave_days',
        'duty_days',
        'absent_days',
        'correction_days',
        'work_minutes',
        'overtime_minutes',
    ];

    /**
     * @param SummaryReportRepository $reports     agregasi kehadiran per pegawai dan departemen
     * @param DepartmentRepository    $departments pilihan departemen dan nama departemen aktif
     */
    public function __construct(
        private readonly SummaryReportRepository $reports,
        private readonly DepartmentRepository $departments,
    ) {
    }

    /**
     * Mengambil rekap payroll satu periode beserta subtotal tiap departemen.
     *
     * Mode kosong ditentukan dari masukan: bila tanggal awal/akhir diisi maka
     * rentang dipakai, selain itu bulan dipakai. Masukan tidak valid atau
     * rentang melebihi `PeriodRange::MAX_DAYS` memakai bulan berjalan dan
     * ditandai `periodInvalid` agar halaman menampilkan peringatan.
     *
     * Aturan bisnis: UI_REPORTS bagian 7.4 (bulan atau rentang periode payroll).
     *
     * @param string|null       $mode         `month` atau `period`, atau null untuk deteksi otomatis
     * @param string|null       $month        bulan `Y-m`, atau null
     * @param string|null       $periodStart  tanggal awal `Y-m-d`, atau null
     * @param string|null       $periodEnd    tanggal akhir `Y-m-d`, atau null
     * @param int|null          $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     * @param DateTimeImmutable $now          waktu aplikasi untuk periode bawaan
     *
     * @return array{
     *     mode: string,
     *     month: string,
     *     periodStart: string,
     *     periodEnd: string,
     *     periodInvalid: bool,
     *     departmentId: int|null,
     *     departmentName: string|null,
     *     departments: list<array<string, mixed>>,
     *     groups: list<array{
     *         departmentId: int,
     *         departmentCode: string,
     *         departmentName: string,
     *         items: list<array<string, mixed>>,
     *         subtotal: array<string, int>
     *     }>
     * } data laporan dan filter yang sudah dinormalkan
     *
     * Contoh: mode month 2026-12 => rekap seluruh pegawai pada Desember 2026.
     */
    public function report(
        ?string $mode,
        ?string $month,
        ?string $periodStart,
        ?string $periodEnd,
        ?int $departmentId,
        DateTimeImmutable $now,
    ): array {
        $period = $this->normalizePeriod($mode, $month, $periodStart, $periodEnd, $now);
        $start  = $period['range']->start();
        $end    = $period['range']->end();

        return [
            'mode'           => $period['mode'],
            'month'          => $period['month'],
            'periodStart'    => $start,
            'periodEnd'      => $end,
            'periodInvalid'  => $period['invalid'],
            'departmentId'   => $departmentId,
            'departmentName' => $this->departmentName($departmentId),
            'departments'    => $this->departments->findAll(),
            'groups'         => $this->groupRows(
                $this->reports->findEmployeeSummaries($start, $end, $departmentId),
                $this->reports->findDepartmentSubtotals($start, $end, $departmentId),
            ),
        ];
    }

    /**
     * Menyiapkan berkas CSV Summary Report beserta subtotal per departemen.
     *
     * Baris pegawai diambil per potongan dari repository; subtotal departemen
     * dihitung database lebih dulu lalu disisipkan setelah kelompok pegawai
     * terakhir pada departemen tersebut. Dengan begitu CSV tetap di-stream dan
     * angkanya identik dengan halaman laporan.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 7 dan UI_REPORTS bagian 7.4.
     *
     * @param string|null       $mode         `month` atau `period`, atau null untuk deteksi otomatis
     * @param string|null       $month        bulan `Y-m`, atau null
     * @param string|null       $periodStart  tanggal awal `Y-m-d`, atau null
     * @param string|null       $periodEnd    tanggal akhir `Y-m-d`, atau null
     * @param int|null          $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     * @param DateTimeImmutable $now          waktu aplikasi untuk periode bawaan
     *
     * @return CsvExport nama berkas, header, dan generator baris CSV
     */
    public function export(
        ?string $mode,
        ?string $month,
        ?string $periodStart,
        ?string $periodEnd,
        ?int $departmentId,
        DateTimeImmutable $now,
    ): CsvExport {
        $period = $this->normalizePeriod($mode, $month, $periodStart, $periodEnd, $now);
        $start  = $period['range']->start();
        $end    = $period['range']->end();
        $name   = $period['mode'] === self::MODE_PERIOD
            ? 'summary-' . $start . '_' . $end . '.csv'
            : 'summary-' . $period['month'] . '.csv';

        return new CsvExport(
            $name,
            [
                'No. Pegawai',
                'Nama',
                'Departemen',
                'Hari Kerja Terjadwal',
                'Hadir',
                'Terlambat (hari)',
                'Total Menit Terlambat',
                'Sakit',
                'Izin',
                'Cuti',
                'Dinas Luar',
                'Alpha',
                'Perlu Koreksi',
                'Total Jam Kerja',
                'Total Lembur (jam)',
            ],
            $this->exportRows($start, $end, $departmentId),
        );
    }

    /**
     * Mengalirkan baris CSV Summary Report satu per satu.
     *
     * @param string   $start        tanggal awal periode `Y-m-d`
     * @param string   $end          tanggal akhir periode `Y-m-d`
     * @param int|null $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     *
     * @return iterable<int, list<string>> baris CSV siap tulis
     */
    private function exportRows(string $start, string $end, ?int $departmentId): iterable
    {
        $subtotals  = [];
        $department = [];

        foreach ($this->reports->findDepartmentSubtotals($start, $end, $departmentId) as $row) {
            $departmentIdValue = (int) ($row['department_id'] ?? 0);

            $subtotals[$departmentIdValue]  = $this->metrics($row);
            $department[$departmentIdValue] = (string) ($row['department_name'] ?? '');
        }

        $currentDepartment = null;

        foreach ($this->reports->iterateEmployeeSummaries($start, $end, $departmentId) as $row) {
            $rowDepartment = (int) ($row['department_id'] ?? 0);

            if ($currentDepartment !== null && $rowDepartment !== $currentDepartment) {
                yield $this->subtotalExportRow(
                    $department[$currentDepartment] ?? '',
                    $subtotals[$currentDepartment] ?? $this->emptyMetrics(),
                );
            }

            $currentDepartment = $rowDepartment;

            yield $this->employeeExportRow($row, $department[$rowDepartment] ?? '');
        }

        if ($currentDepartment !== null) {
            yield $this->subtotalExportRow(
                $department[$currentDepartment] ?? '',
                $subtotals[$currentDepartment] ?? $this->emptyMetrics(),
            );
        }
    }

    /**
     * Mengubah satu baris rekap pegawai menjadi sel CSV.
     *
     * @param array<string, mixed> $row            baris metrik dari repository
     * @param string               $departmentName nama departemen baris
     *
     * @return list<string> sel CSV berurutan sesuai header
     */
    private function employeeExportRow(array $row, string $departmentName): array
    {
        $name = $departmentName === '' ? '-' : $departmentName;

        return [
            (string) ($row['employee_no'] ?? ''),
            (string) ($row['employee_name'] ?? ''),
            $name,
            (string) (int) ($row['scheduled_days'] ?? 0),
            (string) (int) ($row['present_days'] ?? 0),
            (string) (int) ($row['late_days'] ?? 0),
            (string) (int) ($row['late_minutes'] ?? 0),
            (string) (int) ($row['sick_days'] ?? 0),
            (string) (int) ($row['permission_days'] ?? 0),
            (string) (int) ($row['leave_days'] ?? 0),
            (string) (int) ($row['duty_days'] ?? 0),
            (string) (int) ($row['absent_days'] ?? 0),
            (string) (int) ($row['correction_days'] ?? 0),
            format_duration((int) ($row['work_minutes'] ?? 0)),
            format_duration((int) ($row['overtime_minutes'] ?? 0)),
        ];
    }

    /**
     * Membuat baris subtotal departemen pada CSV.
     *
     * @param string             $departmentName nama departemen
     * @param array<string, int> $metrics        metrik hasil agregasi SQL
     *
     * @return list<string> sel CSV baris subtotal
     */
    private function subtotalExportRow(string $departmentName, array $metrics): array
    {
        $name = $departmentName === '' ? '-' : $departmentName;

        return [
            '',
            'Subtotal',
            $name,
            (string) ($metrics['scheduled_days'] ?? 0),
            (string) ($metrics['present_days'] ?? 0),
            (string) ($metrics['late_days'] ?? 0),
            (string) ($metrics['late_minutes'] ?? 0),
            (string) ($metrics['sick_days'] ?? 0),
            (string) ($metrics['permission_days'] ?? 0),
            (string) ($metrics['leave_days'] ?? 0),
            (string) ($metrics['duty_days'] ?? 0),
            (string) ($metrics['absent_days'] ?? 0),
            (string) ($metrics['correction_days'] ?? 0),
            format_duration($metrics['work_minutes'] ?? 0),
            format_duration($metrics['overtime_minutes'] ?? 0),
        ];
    }

    /**
     * Menormalkan mode dan periode filter.
     *
     * @param string|null       $mode  mode masukan, atau null
     * @param string|null       $month bulan masukan `Y-m`, atau null
     * @param string|null       $start tanggal awal masukan `Y-m-d`, atau null
     * @param string|null       $end   tanggal akhir masukan `Y-m-d`, atau null
     * @param DateTimeImmutable $now   waktu aplikasi untuk periode bawaan
     *
     * @return array{range: PeriodRange, invalid: bool, mode: string, month: string} periode terpilih
     */
    private function normalizePeriod(
        ?string $mode,
        ?string $month,
        ?string $start,
        ?string $end,
        DateTimeImmutable $now,
    ): array {
        $startText = trim((string) $start);
        $endText   = trim((string) $end);
        $monthText = trim((string) $month);
        $selected  = $this->selectedMode($mode, $startText, $endText);

        if ($selected === self::MODE_PERIOD) {
            return $this->periodRange($startText, $endText, $now);
        }

        return $this->monthRange($monthText, $now);
    }

    /**
     * Menentukan mode laporan dari masukan pengguna.
     *
     * @param string|null $mode      mode masukan, atau null
     * @param string      $startText tanggal awal yang sudah di-trim
     * @param string      $endText   tanggal akhir yang sudah di-trim
     *
     * @return string mode `month` atau `period`
     */
    private function selectedMode(?string $mode, string $startText, string $endText): string
    {
        $value = trim((string) $mode);

        if ($value === self::MODE_PERIOD || $value === self::MODE_MONTH) {
            return $value;
        }

        return $startText !== '' || $endText !== '' ? self::MODE_PERIOD : self::MODE_MONTH;
    }

    /**
     * Menormalkan rentang periode payroll eksplisit.
     *
     * @param string            $start tanggal awal masukan `Y-m-d`
     * @param string            $end   tanggal akhir masukan `Y-m-d`
     * @param DateTimeImmutable $now   waktu aplikasi untuk periode bawaan
     *
     * @return array{range: PeriodRange, invalid: bool, mode: string, month: string} periode terpilih
     */
    private function periodRange(string $start, string $end, DateTimeImmutable $now): array
    {
        $range = PeriodRange::fromStrings($start, $end);

        if ($range instanceof PeriodRange) {
            return [
                'range'   => $range,
                'invalid' => false,
                'mode'    => self::MODE_PERIOD,
                'month'   => substr($range->start(), 0, 7),
            ];
        }

        return [
            'range'   => PeriodRange::forMonth($now),
            'invalid' => $start !== '' || $end !== '',
            'mode'    => self::MODE_PERIOD,
            'month'   => $now->format(self::MONTH_FORMAT),
        ];
    }

    /**
     * Menormalkan filter bulan menjadi rentang satu bulan penuh.
     *
     * @param string            $month bulan masukan `Y-m`
     * @param DateTimeImmutable $now   waktu aplikasi untuk periode bawaan
     *
     * @return array{range: PeriodRange, invalid: bool, mode: string, month: string} periode terpilih
     */
    private function monthRange(string $month, DateTimeImmutable $now): array
    {
        $range = $this->parseMonth($month);

        if ($range instanceof PeriodRange) {
            return [
                'range'   => $range,
                'invalid' => false,
                'mode'    => self::MODE_MONTH,
                'month'   => $month,
            ];
        }

        return [
            'range'   => PeriodRange::forMonth($now),
            'invalid' => $month !== '',
            'mode'    => self::MODE_MONTH,
            'month'   => $now->format(self::MONTH_FORMAT),
        ];
    }

    /**
     * Mengurai bulan `Y-m` secara ketat.
     *
     * @param string $month bulan `Y-m`
     *
     * @return PeriodRange|null rentang satu bulan, atau null bila bulan tidak sah
     */
    private function parseMonth(string $month): ?PeriodRange
    {
        if ($month === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!' . self::MONTH_FORMAT, $month);

        if (! $date instanceof DateTimeImmutable || $date->format(self::MONTH_FORMAT) !== $month) {
            return null;
        }

        return PeriodRange::forMonth($date);
    }

    /**
     * Mengelompokkan baris pegawai dan subtotal berdasarkan departemen.
     *
     * Loop di sini hanya menyusun struktur tampilan; seluruh nilai metrik
     * berasal dari agregasi SQL repository.
     *
     * @param list<array<string, mixed>> $employees baris metrik per pegawai
     * @param list<array<string, mixed>> $subtotals baris metrik per departemen
     *
     * @return list<array{
     *     departmentId: int,
     *     departmentCode: string,
     *     departmentName: string,
     *     items: list<array<string, mixed>>,
     *     subtotal: array<string, int>
     * }> grup terurut nama departemen
     */
    private function groupRows(array $employees, array $subtotals): array
    {
        $groups = [];

        foreach ($subtotals as $subtotal) {
            $departmentId = (int) ($subtotal['department_id'] ?? 0);

            $groups[$departmentId] = [
                'departmentId'   => $departmentId,
                'departmentCode' => (string) ($subtotal['department_code'] ?? ''),
                'departmentName' => (string) ($subtotal['department_name'] ?? ''),
                'items'          => [],
                'subtotal'       => $this->metrics($subtotal),
            ];
        }

        foreach ($employees as $employee) {
            $departmentId = (int) ($employee['department_id'] ?? 0);

            if (! isset($groups[$departmentId])) {
                $groups[$departmentId] = [
                    'departmentId'   => $departmentId,
                    'departmentCode' => '',
                    'departmentName' => '',
                    'items'          => [],
                    'subtotal'       => $this->emptyMetrics(),
                ];
            }

            $groups[$departmentId]['items'][] = [
                'employeeId'     => (int) ($employee['employee_id'] ?? 0),
                'employeeNo'     => (string) ($employee['employee_no'] ?? ''),
                'employeeName'   => (string) ($employee['employee_name'] ?? ''),
                'departmentName' => (string) ($employee['department_name'] ?? ''),
            ] + $this->metrics($employee);
        }

        return array_values($groups);
    }

    /**
     * Mengubah nilai agregasi database menjadi bilangan bulat.
     *
     * @param array<string, mixed> $row baris hasil agregasi
     *
     * @return array<string, int> metrik dengan kunci tetap
     */
    private function metrics(array $row): array
    {
        $metrics = [];

        foreach (self::METRIC_KEYS as $key) {
            $metrics[$key] = (int) ($row[$key] ?? 0);
        }

        return $metrics;
    }

    /**
     * Menyusun metrik nol untuk departemen yang tidak memiliki subtotal.
     *
     * @return array<string, int> metrik dengan seluruh nilai nol
     */
    private function emptyMetrics(): array
    {
        return array_fill_keys(self::METRIC_KEYS, 0);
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
}
