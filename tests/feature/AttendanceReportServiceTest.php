<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AttendanceReportService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use DateTimeImmutable;

/**
 * Menguji filter, keterangan turunan, periode maksimum, dan paginasi
 * Attendance Report (T-024).
 *
 * Fixture memuat dua departemen, shift, exception, hari libur nasional, dan
 * baris kehadiran dengan status berbeda agar seluruh aturan laporan teruji.
 *
 * @internal
 */
final class AttendanceReportServiceTest extends CIUnitTestCase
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
     * Menyiapkan seluruh data master dan baris kehadiran.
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

        $this->db->table('exception_types')->insert([
            'id'         => 1,
            'code'       => 'SAKIT',
            'name'       => 'Sakit',
            'created_at' => self::NOW,
        ]);

        $this->db->table('holidays')->insert([
            'id'           => 1,
            'holiday_date' => '2026-12-25',
            'name'         => 'Natal',
            'type'         => 'national',
            'created_at'   => self::NOW,
        ]);

        $this->db->table('attendance_daily')->insertBatch([
            $this->attendanceRow(1, 1, '2026-12-01', 'HADIR', 25, 10, 395, 60),
            $this->attendanceRow(2, 2, '2026-12-01', 'HADIR', 0, 0, 420, 0),
            $this->attendanceRow(3, 1, '2026-12-02', 'EXCEPTION', 0, 0, 0, 0, 1),
            $this->attendanceRow(4, 2, '2026-12-03', 'ALPHA', 0, 0, 0, 0),
            $this->attendanceRow(5, 1, '2026-12-04', 'INCOMPLETE', 0, 0, 0, 0),
            $this->attendanceRow(6, 1, '2026-12-05', 'OFF', 0, 0, 0, 0, null, null),
            $this->attendanceRow(7, 1, '2026-12-25', 'LIBUR', 0, 0, 0, 0, null, null),
        ]);
    }

    /**
     * Memastikan periode membatasi baris, urutan stabil, dan keterangan terisi.
     */
    public function testReportFiltersPeriodOrdersRowsAndDerivesDescription(): void
    {
        $result = $this->service()->report(
            '2026-12-01',
            '2026-12-05',
            null,
            null,
            null,
            1,
            25,
            $this->now(),
        );

        self::assertSame('2026-12-01', $result['periodStart']);
        self::assertSame('2026-12-05', $result['periodEnd']);
        self::assertFalse($result['periodInvalid']);
        self::assertSame(6, $result['total']);
        self::assertSame(
            ['2026-12-01', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05'],
            array_map(
                static fn (array $row): string => (string) $row['work_date'],
                $result['items'],
            ),
        );
        self::assertSame('Andi Pratama', (string) $result['items'][0]['employee_name']);
        self::assertSame('Budi Santoso', (string) $result['items'][1]['employee_name']);
        self::assertSame('PAGI', (string) $result['items'][0]['shift_code']);
        self::assertSame(
            'Terlambat 25 mnt; Pulang cepat 10 mnt',
            (string) $result['items'][0]['description'],
        );
        self::assertSame('Sakit', (string) $result['items'][2]['description']);
        self::assertSame('', (string) $result['items'][3]['description']);
    }

    /**
     * Memastikan filter departemen, pegawai, dan status dapat digabung.
     */
    public function testReportFiltersByDepartmentEmployeeAndStatus(): void
    {
        $byDepartment = $this->service()->report(
            '2026-12-01',
            '2026-12-31',
            2,
            null,
            null,
            1,
            25,
            $this->now(),
        );

        self::assertSame(2, $byDepartment['total']);
        self::assertSame(
            ['E002', 'E002'],
            array_map(static fn (array $row): string => (string) $row['employee_no'], $byDepartment['items']),
        );
        self::assertSame('Gudang', (string) $byDepartment['departmentName']);

        $byEmployee = $this->service()->report(
            '2026-12-01',
            '2026-12-31',
            1,
            3,
            null,
            1,
            25,
            $this->now(),
        );
        self::assertSame(0, $byEmployee['total']);

        $byEmployees = $this->service()->report(
            '2026-12-01',
            '2026-12-05',
            null,
            [1, 2],
            'HADIR',
            1,
            25,
            $this->now(),
        );
        self::assertSame([1, 2], $byEmployees['employeeIds']);
        self::assertSame(2, $byEmployees['total']);

        $byStatus = $this->service()->report(
            '2026-12-01',
            '2026-12-05',
            null,
            null,
            'HADIR',
            1,
            25,
            $this->now(),
        );
        self::assertSame(2, $byStatus['total']);

        $unknownStatus = $this->service()->report(
            '2026-12-01',
            '2026-12-05',
            null,
            null,
            'TIDAK_ADA',
            1,
            25,
            $this->now(),
        );
        self::assertSame('', $unknownStatus['status']);
        self::assertSame(6, $unknownStatus['total']);
    }

    /**
     * Memastikan status LIBUR memakai nama hari libur nasional.
     */
    public function testHolidayDescriptionUsesApplicableHolidayName(): void
    {
        $result = $this->service()->report(
            '2026-12-25',
            '2026-12-25',
            null,
            null,
            null,
            1,
            25,
            $this->now(),
        );

        self::assertSame(1, $result['total']);
        self::assertSame('LIBUR', (string) $result['items'][0]['status']);
        self::assertSame('Natal', (string) $result['items'][0]['description']);
    }

    /**
     * Memastikan periode kosong memakai bulan berjalan dan periode tidak sah
     * ditandai sebagai peringatan.
     */
    public function testPeriodDefaultsToCurrentMonthAndFlagsInvalidInput(): void
    {
        $empty = $this->service()->report(null, null, null, null, null, 1, 25, $this->now());

        self::assertSame('2026-12-01', $empty['periodStart']);
        self::assertSame('2026-12-31', $empty['periodEnd']);
        self::assertFalse($empty['periodInvalid']);

        $tooLong = $this->service()->report(
            '2026-12-01',
            '2027-01-15',
            null,
            null,
            null,
            1,
            25,
            $this->now(),
        );

        self::assertTrue($tooLong['periodInvalid']);
        self::assertSame('2026-12-01', $tooLong['periodStart']);
        self::assertSame('2026-12-31', $tooLong['periodEnd']);

        $invalidDate = $this->service()->report(
            '2026-02-31',
            '2026-02-31',
            null,
            null,
            null,
            1,
            25,
            $this->now(),
        );

        self::assertTrue($invalidDate['periodInvalid']);
    }

    /**
     * Memastikan paginasi sisi server membatasi baris dan nomor halaman.
     */
    public function testReportPaginatesAndClampsOutOfRangePage(): void
    {
        $first = $this->service()->report(
            '2026-12-01',
            '2026-12-05',
            null,
            null,
            null,
            1,
            2,
            $this->now(),
        );

        self::assertSame(6, $first['total']);
        self::assertSame(1, $first['page']);
        self::assertCount(2, $first['items']);

        $overflow = $this->service()->report(
            '2026-12-01',
            '2026-12-05',
            null,
            null,
            null,
            99,
            2,
            $this->now(),
        );

        self::assertSame(3, $overflow['page']);
        self::assertCount(2, $overflow['items']);
        self::assertSame('2026-12-05', (string) $overflow['items'][1]['work_date']);
    }

    /**
     * Memastikan pilihan pegawai mengikuti departemen dan pilihan departemen
     * tetap tersedia untuk admin/HR.
     */
    public function testReportProvidesScopedFilterOptions(): void
    {
        $operational = $this->service()->report(
            '2026-12-01',
            '2026-12-05',
            1,
            null,
            null,
            1,
            25,
            $this->now(),
        );

        self::assertSame(
            ['Andi Pratama', 'Cici Lestari'],
            array_map(static fn (array $row): string => (string) $row['name'], $operational['employees']),
        );
        self::assertSame(
            ['Gudang', 'Operasional'],
            array_map(static fn (array $row): string => (string) $row['name'], $operational['departments']),
        );

        $noScope = $this->service()->report(
            '2026-12-01',
            '2026-12-05',
            0,
            null,
            null,
            1,
            25,
            $this->now(),
        );

        self::assertSame(0, $noScope['total']);
        self::assertSame([], $noScope['employees']);
        self::assertNull($noScope['departmentName']);
    }

    /**
     * Memanggil layanan laporan tanpa instance bersama antar-tes.
     *
     * @return AttendanceReportService layanan baru
     */
    private function service(): AttendanceReportService
    {
        return Services::attendanceReportService(false);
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
