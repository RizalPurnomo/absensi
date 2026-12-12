<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AttendanceReportService;
use App\Services\SummaryReportService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use DateTimeImmutable;

/**
 * Menguji agregasi, subtotal departemen, filter periode, dan konsistensi
 * Summary Report dengan Attendance Report (T-025).
 *
 * Fixture memuat dua departemen, empat jenis exception, dan baris kehadiran
 * dengan seluruh status agar metrik payroll teruji.
 *
 * @internal
 */
final class SummaryReportServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Waktu acuan data uji. */
    private const NOW = '2026-12-15 12:00:00';

    /**
     * Menyiapkan data master dan baris kehadiran untuk seluruh skenario.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->table('departments')->insertBatch([
            $this->departmentRow(1, 'OPS', 'Operasional'),
            $this->departmentRow(2, 'GDG', 'Gudang'),
        ]);

        $this->db->table('employees')->insertBatch([
            $this->employeeRow(1, 'E001', '1001', 'Andi Pratama', 1),
            $this->employeeRow(2, 'E002', '1002', 'Budi Santoso', 2),
            $this->employeeRow(3, 'E003', '1003', 'Cici Lestari', 1),
        ]);

        $this->db->table('shifts')->insert([
            'id'         => 1,
            'code'       => 'PAGI',
            'name'       => 'Shift Pagi',
            'start_time' => '08:00:00',
            'end_time'   => '16:00:00',
            'created_at' => self::NOW,
        ]);

        $this->db->table('exception_types')->insertBatch([
            $this->exceptionRow(1, 'SAKIT', 'Sakit'),
            $this->exceptionRow(2, 'IZIN', 'Izin'),
            $this->exceptionRow(3, 'CUTI', 'Cuti'),
            $this->exceptionRow(4, 'DINAS', 'Dinas Luar'),
        ]);

        $this->db->table('attendance_daily')->insertBatch([
            $this->attendanceRow(1, 1, '2026-12-01', 'HADIR', 25, 10, 395, 60),
            $this->attendanceRow(2, 1, '2026-12-02', 'EXCEPTION', 0, 0, 0, 0, 1),
            $this->attendanceRow(3, 1, '2026-12-03', 'ALPHA', 0, 0, 0, 0),
            $this->attendanceRow(4, 1, '2026-12-04', 'INCOMPLETE', 0, 0, 0, 0),
            $this->attendanceRow(5, 1, '2026-12-05', 'OFF', 0, 0, 0, 0, null, null),
            $this->attendanceRow(6, 1, '2026-12-06', 'LIBUR', 0, 0, 0, 0, null, null),
            $this->attendanceRow(7, 1, '2026-12-25', 'HADIR', 0, 0, 420, 0),
            $this->attendanceRow(8, 2, '2026-12-01', 'HADIR', 0, 0, 420, 0),
            $this->attendanceRow(9, 2, '2026-12-02', 'EXCEPTION', 0, 0, 0, 0, 2),
            $this->attendanceRow(10, 2, '2026-12-03', 'EXCEPTION', 0, 0, 0, 0, 3),
            $this->attendanceRow(11, 2, '2026-12-04', 'EXCEPTION', 0, 0, 0, 0, 4),
            $this->attendanceRow(12, 2, '2026-12-05', 'PENDING', 0, 0, 0, 0),
            $this->attendanceRow(13, 3, '2026-12-01', 'HADIR', 15, 0, 405, 30),
            $this->attendanceRow(14, 1, '2027-01-02', 'HADIR', 0, 0, 420, 0),
        ]);
    }

    /**
     * Memastikan metrik per pegawai dan subtotal departemen sesuai aturan
     * BUSINESS_RULES bagian 7.
     */
    public function testReportAggregatesMetricsAndDepartmentSubtotals(): void
    {
        $result = $this->service()->report(
            SummaryReportService::MODE_MONTH,
            '2026-12',
            null,
            null,
            null,
            $this->now(),
        );

        self::assertSame('2026-12-01', $result['periodStart']);
        self::assertSame('2026-12-31', $result['periodEnd']);
        self::assertFalse($result['periodInvalid']);
        self::assertSame('2026-12', $result['month']);
        self::assertCount(2, $result['groups']);

        $operational = $this->group($result['groups'], 'Operasional');

        self::assertCount(2, $operational['items']);
        self::assertSame(
            [
                'scheduled_days'   => 6,
                'present_days'     => 3,
                'late_days'        => 2,
                'late_minutes'     => 40,
                'sick_days'        => 1,
                'permission_days'  => 0,
                'leave_days'       => 0,
                'duty_days'        => 0,
                'absent_days'      => 1,
                'correction_days'  => 1,
                'work_minutes'     => 1220,
                'overtime_minutes' => 90,
            ],
            $operational['subtotal'],
        );
        self::assertSame(
            [
                'employeeId'       => 1,
                'employeeNo'       => 'E001',
                'employeeName'     => 'Andi Pratama',
                'departmentName'   => 'Operasional',
                'scheduled_days'   => 5,
                'present_days'     => 2,
                'late_days'        => 1,
                'late_minutes'     => 25,
                'sick_days'        => 1,
                'permission_days'  => 0,
                'leave_days'       => 0,
                'duty_days'        => 0,
                'absent_days'      => 1,
                'correction_days'  => 1,
                'work_minutes'     => 815,
                'overtime_minutes' => 60,
            ],
            $operational['items'][0],
        );

        $warehouse = $this->group($result['groups'], 'Gudang');

        self::assertCount(1, $warehouse['items']);
        self::assertSame(
            [
                'employeeId'       => 2,
                'employeeNo'       => 'E002',
                'employeeName'     => 'Budi Santoso',
                'departmentName'   => 'Gudang',
                'scheduled_days'   => 5,
                'present_days'     => 1,
                'late_days'        => 0,
                'late_minutes'     => 0,
                'sick_days'        => 0,
                'permission_days'  => 1,
                'leave_days'       => 1,
                'duty_days'        => 1,
                'absent_days'      => 0,
                'correction_days'  => 1,
                'work_minutes'     => 420,
                'overtime_minutes' => 0,
            ],
            $warehouse['items'][0],
        );
    }

    /**
     * Memastikan total Summary Report sama dengan penjumlahan Attendance
     * Report pada periode yang sama.
     */
    public function testSummaryTotalsMatchAttendanceReport(): void
    {
        $summary  = $this->service()->report(
            SummaryReportService::MODE_MONTH,
            '2026-12',
            null,
            null,
            null,
            $this->now(),
        );
        $attendance = Services::attendanceReportService(false)->report(
            '2026-12-01',
            '2026-12-31',
            null,
            null,
            null,
            1,
            100,
            $this->now(),
        );

        self::assertCount(13, $attendance['items']);

        $totals = $this->summaryTotals($summary['groups']);

        self::assertSame($this->countStatus($attendance['items'], 'HADIR'), $totals['present_days']);
        self::assertSame($this->countStatus($attendance['items'], 'ALPHA'), $totals['absent_days']);
        self::assertSame(
            $this->countStatuses($attendance['items'], ['INCOMPLETE', 'PENDING']),
            $totals['correction_days'],
        );
        self::assertSame(
            $this->countScheduled($attendance['items']),
            $totals['scheduled_days'],
        );
        self::assertSame($this->sumMetric($attendance['items'], 'late_minutes'), $totals['late_minutes']);
        self::assertSame($this->countLateDays($attendance['items']), $totals['late_days']);
        self::assertSame($this->sumMetric($attendance['items'], 'work_minutes'), $totals['work_minutes']);
        self::assertSame($this->sumMetric($attendance['items'], 'overtime_minutes'), $totals['overtime_minutes']);
        self::assertSame(1, $totals['sick_days']);
        self::assertSame(1, $totals['permission_days']);
        self::assertSame(1, $totals['leave_days']);
        self::assertSame(1, $totals['duty_days']);
    }

    /**
     * Memastikan filter bulan dan rentang periode payroll dinormalkan dengan
     * peringatan saat masukan tidak valid atau melebihi 31 hari.
     */
    public function testReportNormalizesMonthAndPayrollPeriodRange(): void
    {
        $default = $this->service()->report(null, null, null, null, null, $this->now());

        self::assertSame(SummaryReportService::MODE_MONTH, $default['mode']);
        self::assertSame('2026-12', $default['month']);
        self::assertSame('2026-12-01', $default['periodStart']);
        self::assertFalse($default['periodInvalid']);

        $automaticRange = $this->service()->report(
            null,
            '2026-12',
            '2026-12-05',
            '2026-12-08',
            null,
            $this->now(),
        );

        self::assertSame(SummaryReportService::MODE_PERIOD, $automaticRange['mode']);
        self::assertSame('2026-12-05', $automaticRange['periodStart']);
        self::assertSame('2026-12-08', $automaticRange['periodEnd']);
        self::assertFalse($automaticRange['periodInvalid']);

        $tooLong = $this->service()->report(
            SummaryReportService::MODE_PERIOD,
            null,
            '2026-12-01',
            '2027-01-15',
            null,
            $this->now(),
        );

        self::assertTrue($tooLong['periodInvalid']);
        self::assertSame('2026-12-01', $tooLong['periodStart']);
        self::assertSame('2026-12-31', $tooLong['periodEnd']);

        $invalidMonth = $this->service()->report(
            SummaryReportService::MODE_MONTH,
            '2026-13',
            null,
            null,
            null,
            $this->now(),
        );

        self::assertTrue($invalidMonth['periodInvalid']);
        self::assertSame('2026-12', $invalidMonth['month']);

        $february = $this->service()->report(
            SummaryReportService::MODE_MONTH,
            '2026-02',
            null,
            null,
            null,
            $this->now(),
        );

        self::assertSame('2026-02-01', $february['periodStart']);
        self::assertSame('2026-02-28', $february['periodEnd']);
    }

    /**
     * Memastikan departemen `0` tidak membocorkan data dan filter departemen
     * hanya mengembalikan grup terkait.
     */
    public function testReportRestrictsRowsByDepartment(): void
    {
        $warehouse = $this->service()->report(
            SummaryReportService::MODE_MONTH,
            '2026-12',
            null,
            null,
            2,
            $this->now(),
        );

        self::assertSame('Gudang', $warehouse['departmentName']);
        self::assertCount(1, $warehouse['groups']);
        self::assertSame('Gudang', $warehouse['groups'][0]['departmentName']);

        $noDepartment = $this->service()->report(
            SummaryReportService::MODE_MONTH,
            '2026-12',
            null,
            null,
            0,
            $this->now(),
        );

        self::assertSame([], $noDepartment['groups']);
        self::assertNull($noDepartment['departmentName']);
    }

    /**
     * Memastikan laporan 500 pegawai selama 31 hari selesai di bawah 5 detik.
     */
    public function testReportHandlesFiveHundredEmployeesWithinFiveSeconds(): void
    {
        $employees = [];
        $attendance = [];

        for ($index = 1; $index <= 500; $index++) {
            $employeeId = 1000 + $index;
            $employees[] = $this->employeeRow(
                $employeeId,
                sprintf('B%03d', $index),
                (string) (2000 + $index),
                'Pegawai ' . $index,
                1,
            );

            for ($day = 1; $day <= 31; $day++) {
                $attendance[] = $this->attendanceRow(
                    $employeeId * 100 + $day,
                    $employeeId,
                    sprintf('2026-10-%02d', $day),
                    'HADIR',
                    0,
                    0,
                    420,
                    0,
                );
            }
        }

        $this->db->table('employees')->insertBatch($employees);
        $this->db->table('attendance_daily')->insertBatch($attendance);

        $started = microtime(true);
        $result  = $this->service()->report(
            SummaryReportService::MODE_MONTH,
            '2026-10',
            null,
            null,
            null,
            $this->now(),
        );
        $elapsed = microtime(true) - $started;

        self::assertCount(500, $result['groups'][0]['items']);
        self::assertLessThan(5.0, $elapsed, 'Summary Report 500 pegawai melebihi 5 detik.');
    }

    /**
     * Memanggil layanan laporan tanpa instance bersama antar-tes.
     *
     * @return SummaryReportService layanan baru
     */
    private function service(): SummaryReportService
    {
        return Services::summaryReportService(false);
    }

    /**
     * Membuat waktu acuan data uji.
     *
     * @return DateTimeImmutable waktu `2026-12-15 12:00:00`
     */
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }

    /**
     * Mencari grup departemen berdasarkan namanya.
     *
     * @param list<array<string, mixed>> $groups grup hasil laporan
     * @param string                     $name   nama departemen
     *
     * @return array<string, mixed> grup yang dicari
     */
    private function group(array $groups, string $name): array
    {
        foreach ($groups as $group) {
            if ((string) ($group['departmentName'] ?? '') === $name) {
                return $group;
            }
        }

        self::fail('Grup departemen "' . $name . '" tidak ditemukan.');
    }

    /**
     * Menjumlahkan seluruh metrik pada semua subtotal departemen.
     *
     * @param list<array<string, mixed>> $groups grup hasil laporan
     *
     * @return array<string, int> total metrik seluruh departemen
     */
    private function summaryTotals(array $groups): array
    {
        $totals = [
            'scheduled_days'   => 0,
            'present_days'     => 0,
            'late_days'        => 0,
            'late_minutes'     => 0,
            'sick_days'        => 0,
            'permission_days'  => 0,
            'leave_days'       => 0,
            'duty_days'        => 0,
            'absent_days'      => 0,
            'correction_days'  => 0,
            'work_minutes'     => 0,
            'overtime_minutes' => 0,
        ];

        foreach ($groups as $group) {
            foreach ($totals as $key => $value) {
                $totals[$key] = $value + (int) ($group['subtotal'][$key] ?? 0);
            }
        }

        return $totals;
    }

    /**
     * Menghitung baris dengan satu status tertentu.
     *
     * @param list<array<string, mixed>> $items  baris Attendance Report
     * @param string                     $status status yang dihitung
     *
     * @return int jumlah baris
     */
    private function countStatus(array $items, string $status): int
    {
        return count(array_filter(
            $items,
            static fn (array $row): bool => (string) ($row['status'] ?? '') === $status,
        ));
    }

    /**
     * Menghitung baris dengan salah satu status tertentu.
     *
     * @param list<array<string, mixed>> $items    baris Attendance Report
     * @param list<string>               $statuses status yang dihitung
     *
     * @return int jumlah baris
     */
    private function countStatuses(array $items, array $statuses): int
    {
        return count(array_filter(
            $items,
            static fn (array $row): bool => in_array((string) ($row['status'] ?? ''), $statuses, true),
        ));
    }

    /**
     * Menghitung hari kerja terjadwal dari baris Attendance Report.
     *
     * @param list<array<string, mixed>> $items baris Attendance Report
     *
     * @return int jumlah baris selain LIBUR/OFF
     */
    private function countScheduled(array $items): int
    {
        return count(array_filter(
            $items,
            static fn (array $row): bool => ! in_array((string) ($row['status'] ?? ''), ['LIBUR', 'OFF'], true),
        ));
    }

    /**
     * Menghitung baris dengan menit terlambat lebih dari nol.
     *
     * @param list<array<string, mixed>> $items baris Attendance Report
     *
     * @return int jumlah baris terlambat
     */
    private function countLateDays(array $items): int
    {
        return count(array_filter(
            $items,
            static fn (array $row): bool => (int) ($row['late_minutes'] ?? 0) > 0,
        ));
    }

    /**
     * Menjumlahkan satu kolom metrik pada baris Attendance Report.
     *
     * @param list<array<string, mixed>> $items baris Attendance Report
     * @param string                     $key   nama kolom metrik
     *
     * @return int jumlah nilai kolom
     */
    private function sumMetric(array $items, string $key): int
    {
        return array_sum(array_map(
            static fn (array $row): int => (int) ($row[$key] ?? 0),
            $items,
        ));
    }

    /**
     * Membuat baris departemen uji.
     *
     * @param int    $id   ID departemen
     * @param string $code kode departemen
     * @param string $name nama departemen
     *
     * @return array<string, mixed> baris siap insert
     */
    private function departmentRow(int $id, string $code, string $name): array
    {
        return [
            'id'         => $id,
            'parent_id'  => null,
            'code'       => $code,
            'name'       => $name,
            'created_at' => self::NOW,
        ];
    }

    /**
     * Membuat baris pegawai uji.
     *
     * @param int    $id           ID pegawai
     * @param string $employeeNo   nomor pegawai
     * @param string $pin          PIN mesin
     * @param string $name         nama pegawai
     * @param int    $departmentId ID departemen
     *
     * @return array<string, mixed> baris siap insert
     */
    private function employeeRow(
        int $id,
        string $employeeNo,
        string $pin,
        string $name,
        int $departmentId,
    ): array {
        return [
            'id'            => $id,
            'employee_no'   => $employeeNo,
            'pin'           => $pin,
            'name'          => $name,
            'department_id' => $departmentId,
            'join_date'     => '2025-01-01',
            'resign_date'   => null,
            'status'        => 'active',
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Membuat baris jenis exception uji.
     *
     * @param int    $id   ID jenis exception
     * @param string $code kode jenis exception
     * @param string $name nama jenis exception
     *
     * @return array<string, mixed> baris siap insert
     */
    private function exceptionRow(int $id, string $code, string $name): array
    {
        return [
            'id'         => $id,
            'code'       => $code,
            'name'       => $name,
            'created_at' => self::NOW,
        ];
    }

    /**
     * Membuat satu baris kehadiran uji.
     *
     * @param int      $id            ID baris
     * @param int      $employeeId    ID pegawai
     * @param string   $workDate      tanggal kerja `Y-m-d`
     * @param string   $status        status kehadiran
     * @param int      $lateMinutes   menit terlambat
     * @param int      $earlyMinutes  menit pulang cepat
     * @param int      $workMinutes   menit kerja
     * @param int      $overtime      menit lembur
     * @param int|null $exceptionType ID jenis exception, atau null
     * @param int|null $shiftId       ID shift, atau null untuk OFF/LIBUR
     *
     * @return array<string, mixed> baris siap insert
     */
    private function attendanceRow(
        int $id,
        int $employeeId,
        string $workDate,
        string $status,
        int $lateMinutes,
        int $earlyMinutes,
        int $workMinutes,
        int $overtime,
        ?int $exceptionType = null,
        ?int $shiftId = 1,
    ): array {
        return [
            'id'                  => $id,
            'employee_id'         => $employeeId,
            'work_date'           => $workDate,
            'shift_id'            => $shiftId,
            'shift_start'         => $shiftId === null ? null : $workDate . ' 08:00:00',
            'shift_end'           => $shiftId === null ? null : $workDate . ' 16:00:00',
            'first_in'            => $status === 'HADIR' ? $workDate . ' 08:00:00' : null,
            'last_out'            => $status === 'HADIR' ? $workDate . ' 16:00:00' : null,
            'punch_count'         => $status === 'HADIR' ? 2 : 0,
            'status'              => $status,
            'exception_type_id'   => $exceptionType,
            'late_minutes'        => $lateMinutes,
            'early_leave_minutes' => $earlyMinutes,
            'work_minutes'        => $workMinutes,
            'overtime_minutes'    => $overtime,
            'calculated_at'       => self::NOW,
            'created_at'          => self::NOW,
        ];
    }
}
