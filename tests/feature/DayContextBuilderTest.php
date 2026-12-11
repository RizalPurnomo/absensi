<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Attendance\AttendanceCalculator;
use App\Domain\Attendance\AttendanceStatus;
use App\Domain\Attendance\DayContext;
use App\Domain\Attendance\DayResult;
use App\Domain\Attendance\Policy;
use Config\Services;
use DateTimeImmutable;
use RuntimeException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * Menguji perakitan `DayContext` dari database (T-019).
 *
 * Fixture memakai tanggal tetap Desember 2026 agar hari kerja, hari off, dan
 * tanggal merah stabil. Setiap kasus membandingkan hasil `AttendanceCalculator`
 * dengan tabel BUSINESS_RULES bagian 6 nomor 10-13 serta perilaku exception
 * parsial pada BUSINESS_RULES bagian 5.
 *
 * @internal
 */
final class DayContextBuilderTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Waktu acuan data uji. */
    private const NOW = '2026-12-01 00:00:00';

    /** ID shift pagi pada fixture. */
    private const SHIFT_PAGI = 1;

    /** ID shift malam lintas hari pada fixture. */
    private const SHIFT_MALAM = 2;

    /** ID jenis exception sakit pada fixture. */
    private const TYPE_SAKIT = 1;

    /**
     * Menyiapkan departemen, pegawai, shift, device, dan jenis exception.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->table('departments')->insert([
            'id'         => 1,
            'parent_id'  => null,
            'code'       => 'OPS',
            'name'       => 'Operasional',
            'created_at' => self::NOW,
        ]);

        $this->db->table('employees')->insertBatch([
            $this->employeeRow(1, 'E001', '1001', 'active', '2025-01-01', null),
            $this->employeeRow(2, 'E002', '1002', 'active', '2026-12-07', null),
            $this->employeeRow(3, 'E003', '1003', 'inactive', '2025-01-01', null),
            $this->employeeRow(4, 'E004', '1004', 'active', '2025-01-01', '2026-12-01'),
        ]);

        $this->db->table('shifts')->insertBatch([
            [
                'id'                       => self::SHIFT_PAGI,
                'code'                     => 'PAGI',
                'name'                     => 'Shift Pagi',
                'start_time'               => '08:00:00',
                'end_time'                 => '16:00:00',
                'is_overnight'             => 0,
                'checkin_open_before_min'  => 180,
                'checkout_close_after_min' => 360,
                'late_tolerance_min'       => 10,
                'early_leave_tolerance_min' => 0,
                'break_start'              => '12:00:00',
                'break_duration_min'       => 60,
                'min_work_min'             => 0,
                'overtime_min_min'         => 30,
                'overtime_step_min'        => 30,
                'is_active'                => 1,
                'created_at'               => self::NOW,
            ],
            [
                'id'                       => self::SHIFT_MALAM,
                'code'                     => 'MALAM',
                'name'                     => 'Shift Malam',
                'start_time'               => '22:00:00',
                'end_time'                 => '06:00:00',
                'is_overnight'             => 1,
                'checkin_open_before_min'  => 180,
                'checkout_close_after_min' => 360,
                'late_tolerance_min'       => 10,
                'early_leave_tolerance_min' => 0,
                'break_start'              => null,
                'break_duration_min'       => 0,
                'min_work_min'             => 0,
                'overtime_min_min'         => 30,
                'overtime_step_min'        => 30,
                'is_active'                => 1,
                'created_at'               => self::NOW,
            ],
        ]);

        $this->db->table('devices')->insert([
            'id'            => 1,
            'serial_number' => 'TEST0001',
            'name'          => 'Mesin Uji',
            'timezone'      => 'Asia/Jakarta',
            'status'        => 'active',
            'created_at'    => self::NOW,
        ]);

        $this->db->table('exception_types')->insert([
            'id'                => self::TYPE_SAKIT,
            'code'              => 'SAKIT',
            'name'              => 'Sakit',
            'counts_as_present' => 0,
            'is_paid'           => 1,
            'requires_attachment' => 1,
            'is_active'         => 1,
            'created_at'        => self::NOW,
        ]);
    }

    /**
     * Kasus 11: hari Minggu tanpa jadwal dengan tap 09:00 dan 13:00.
     */
    public function testOffDayWithTwoPunchesMatchesCaseEleven(): void
    {
        $this->insertTap('2026-12-06 09:00:00');
        $this->insertTap('2026-12-06 13:00:00');

        $context = $this->contextOrFail('2026-12-06');

        self::assertNull($context->shift);
        self::assertFalse($context->isHoliday);
        self::assertCount(2, $context->punches);

        $result = $this->calculate($context, '2026-12-07 09:00');

        self::assertSame(AttendanceStatus::DayOff, $result->status);
        self::assertSame(240, $result->workMinutes);
        self::assertSame(240, $result->overtimeMinutes);
    }

    /**
     * Kasus 12: tanggal merah dengan jadwal dan tanpa tap menghasilkan LIBUR.
     */
    public function testHolidayWithoutOverrideMatchesCaseTwelve(): void
    {
        $this->insertSchedule('2026-12-07', self::SHIFT_PAGI);
        $this->insertHoliday('2026-12-07', null);

        $context = $this->contextOrFail('2026-12-07');

        self::assertNotNull($context->shift);
        self::assertTrue($context->isHoliday);
        self::assertSame(AttendanceStatus::Holiday, $this->calculate($context, '2026-12-07 09:00')->status);
    }

    /**
     * Jadwal bertanda `override_holiday` tetap dihitung sebagai hari kerja.
     */
    public function testOverrideHolidayKeepsScheduledWork(): void
    {
        $this->insertSchedule('2026-12-07', self::SHIFT_PAGI, true);
        $this->insertHoliday('2026-12-07', null);
        $this->insertTap('2026-12-07 07:55:00');
        $this->insertTap('2026-12-07 16:05:00');

        $context = $this->contextOrFail('2026-12-07');

        self::assertFalse($context->isHoliday);

        $result = $this->calculate($context, '2026-12-08 09:00');

        self::assertSame(AttendanceStatus::Present, $result->status);
        self::assertSame(420, $result->workMinutes);
    }

    /**
     * Kasus 10: exception seharian yang disetujui menghasilkan EXCEPTION.
     */
    public function testFullDayExceptionMatchesCaseTen(): void
    {
        $this->insertSchedule('2026-12-07', self::SHIFT_PAGI);
        $this->insertException('2026-12-07', '2026-12-07');

        $context = $this->contextOrFail('2026-12-07');

        self::assertSame(self::TYPE_SAKIT, $context->fullDayExceptionTypeId);

        $result = $this->calculate($context, '2026-12-08 09:00');

        self::assertSame(AttendanceStatus::Exception, $result->status);
        self::assertSame(self::TYPE_SAKIT, $result->exceptionTypeId);
    }

    /**
     * Kasus 13: cuti beberapa hari yang melewati tanggal merah tetap LIBUR pada hari libur.
     */
    public function testHolidayWinsOverFullDayExceptionAcrossDateRange(): void
    {
        foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'] as $date) {
            $this->insertSchedule($date, self::SHIFT_PAGI);
        }

        $this->insertHoliday('2026-12-09', null);
        $this->insertException('2026-12-07', '2026-12-11');

        $holidayContext = $this->contextOrFail('2026-12-09');

        self::assertTrue($holidayContext->isHoliday);
        self::assertNull($holidayContext->fullDayExceptionTypeId);
        self::assertSame(
            AttendanceStatus::Holiday,
            $this->calculate($holidayContext, '2026-12-10 09:00')->status,
        );

        $cutiContext = $this->contextOrFail('2026-12-08');

        self::assertSame(self::TYPE_SAKIT, $cutiContext->fullDayExceptionTypeId);
        self::assertSame(
            AttendanceStatus::Exception,
            $this->calculate($cutiContext, '2026-12-10 09:00')->status,
        );
    }

    /**
     * Exception parsial yang menutupi awal shift menggeser jam masuk efektif.
     */
    public function testPartialExceptionAtShiftStartMovesEffectiveStart(): void
    {
        $this->insertSchedule('2026-12-07', self::SHIFT_PAGI);
        $this->insertException('2026-12-07', '2026-12-07', '08:00:00', '10:00:00');
        $this->insertTap('2026-12-07 10:00:00');
        $this->insertTap('2026-12-07 16:00:00');

        $context = $this->contextOrFail('2026-12-07');

        self::assertSame('2026-12-07 10:00:00', $this->format($context->effectiveStart));
        self::assertNull($context->effectiveEnd);

        $result = $this->calculate($context, '2026-12-08 09:00');

        self::assertSame(AttendanceStatus::Present, $result->status);
        self::assertSame(0, $result->lateMinutes);
        self::assertSame(300, $result->workMinutes);
    }

    /**
     * Exception parsial yang menutupi akhir shift menggeser jam pulang efektif.
     */
    public function testPartialExceptionAtShiftEndMovesEffectiveEnd(): void
    {
        $this->insertSchedule('2026-12-07', self::SHIFT_PAGI);
        $this->insertException('2026-12-07', '2026-12-07', '14:00:00', '16:00:00');
        $this->insertTap('2026-12-07 08:00:00');
        $this->insertTap('2026-12-07 14:00:00');

        $context = $this->contextOrFail('2026-12-07');

        self::assertNull($context->effectiveStart);
        self::assertSame('2026-12-07 14:00:00', $this->format($context->effectiveEnd));

        $result = $this->calculate($context, '2026-12-08 09:00');

        self::assertSame(AttendanceStatus::Present, $result->status);
        self::assertSame(0, $result->earlyLeaveMinutes);
        self::assertSame(300, $result->workMinutes);
    }

    /**
     * Exception parsial di tengah shift diabaikan pada v1.
     */
    public function testPartialExceptionInMiddleIsIgnored(): void
    {
        $this->insertSchedule('2026-12-07', self::SHIFT_PAGI);
        $this->insertException('2026-12-07', '2026-12-07', '12:00:00', '13:00:00');
        $this->insertTap('2026-12-07 08:00:00');
        $this->insertTap('2026-12-07 16:00:00');

        $context = $this->contextOrFail('2026-12-07');

        self::assertNull($context->effectiveStart);
        self::assertNull($context->effectiveEnd);
        self::assertSame(420, $this->calculate($context, '2026-12-08 09:00')->workMinutes);
    }

    /**
     * Exception parsial yang menutupi awal dan akhir shift diperlakukan seharian.
     */
    public function testPartialExceptionCoveringWholeShiftBecomesFullDay(): void
    {
        $this->insertSchedule('2026-12-07', self::SHIFT_PAGI);
        $this->insertException('2026-12-07', '2026-12-07', '07:00:00', '17:00:00');

        $context = $this->contextOrFail('2026-12-07');

        self::assertSame(self::TYPE_SAKIT, $context->fullDayExceptionTypeId);
        self::assertNull($context->effectiveStart);
        self::assertNull($context->effectiveEnd);
    }

    /**
     * Tap setelah tengah malam tetap milik tanggal kerja shift lintas hari.
     */
    public function testOvernightTapAfterMidnightBelongsToPreviousDate(): void
    {
        $this->insertSchedule('2026-12-04', self::SHIFT_MALAM);
        $this->insertTap('2026-12-04 21:50:00');
        $this->insertTap('2026-12-05 06:10:00');

        $context = $this->contextOrFail('2026-12-04');

        self::assertCount(2, $context->punches);

        $result = $this->calculate($context, '2026-12-05 09:00');

        self::assertSame(AttendanceStatus::Present, $result->status);
        self::assertSame(480, $result->workMinutes);
        self::assertSame(0, $result->overtimeMinutes);
    }

    /**
     * Pegawai nonaktif tidak menghasilkan konteks sehingga tidak dibuatkan baris.
     */
    public function testInactiveEmployeeIsNotCalculated(): void
    {
        self::assertNull($this->build('2026-12-07', 3));
    }

    /**
     * Tanggal sebelum `join_date` tidak menghasilkan konteks.
     */
    public function testDateBeforeJoinIsNotCalculated(): void
    {
        self::assertNull($this->build('2026-12-06', 2));
        self::assertNotNull($this->build('2026-12-07', 2));
    }

    /**
     * Tanggal sesudah `resign_date` tidak menghasilkan konteks.
     */
    public function testDateAfterResignIsNotCalculated(): void
    {
        self::assertNull($this->build('2026-12-02', 4));
        self::assertNotNull($this->build('2026-12-01', 4));
    }

    /**
     * ID pegawai yang tidak ada tidak menghasilkan konteks.
     */
    public function testUnknownEmployeeIsNotCalculated(): void
    {
        self::assertNull($this->build('2026-12-07', 999));
    }

    /**
     * Merakit konteks atau melempar galat bila konteks tidak terbentuk.
     *
     * @param string $date       tanggal kerja `Y-m-d`
     * @param int    $employeeId ID pegawai
     *
     * @return DayContext konteks yang siap dihitung
     */
    private function contextOrFail(string $date, int $employeeId = 1): DayContext
    {
        $context = $this->build($date, $employeeId);

        if ($context === null) {
            throw new RuntimeException('Konteks tidak terbentuk untuk ' . $date . '.');
        }

        return $context;
    }

    /**
     * Memanggil perakit konteks dari service container.
     *
     * @param string $date       tanggal kerja `Y-m-d`
     * @param int    $employeeId ID pegawai
     *
     * @return DayContext|null konteks, atau null bila pegawai tidak dihitung
     */
    private function build(string $date, int $employeeId): ?DayContext
    {
        return Services::dayContextBuilder()->build($employeeId, new DateTimeImmutable($date));
    }

    /**
     * Menghitung konteks dengan kebijakan bawaan.
     *
     * @param DayContext $context konteks hari
     * @param string     $now     waktu sekarang `Y-m-d H:i`
     *
     * @return DayResult hasil kalkulasi
     */
    private function calculate(DayContext $context, string $now): DayResult
    {
        return (new AttendanceCalculator(new Policy()))->calculate($context, new DateTimeImmutable($now));
    }

    /**
     * Membuat baris pegawai uji.
     *
     * @param int         $id          ID pegawai
     * @param string      $employeeNo  nomor pegawai
     * @param string      $pin         PIN mesin
     * @param string      $status      status pegawai
     * @param string      $joinDate    tanggal masuk `Y-m-d`
     * @param string|null $resignDate  tanggal keluar `Y-m-d`, atau null
     *
     * @return array<string, mixed> baris siap insert
     */
    private function employeeRow(
        int $id,
        string $employeeNo,
        string $pin,
        string $status,
        string $joinDate,
        ?string $resignDate,
    ): array {
        return [
            'id'            => $id,
            'employee_no'   => $employeeNo,
            'pin'           => $pin,
            'name'          => 'Pegawai ' . $employeeNo,
            'department_id' => 1,
            'join_date'     => $joinDate,
            'resign_date'   => $resignDate,
            'status'        => $status,
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Menyisipkan jadwal satu tanggal.
     *
     * @param string $date            tanggal kerja `Y-m-d`
     * @param int    $shiftId         ID shift
     * @param bool   $overrideHoliday true bila tetap bekerja pada tanggal merah
     */
    private function insertSchedule(
        string $date,
        int $shiftId,
        bool $overrideHoliday = false,
    ): void {
        $this->db->table('schedules')->insert([
            'employee_id'      => 1,
            'work_date'        => $date,
            'shift_id'         => $shiftId,
            'override_holiday' => $overrideHoliday ? 1 : 0,
            'source'           => 'manual',
            'created_at'       => self::NOW,
        ]);
    }

    /**
     * Menyisipkan tanggal merah.
     *
     * @param string   $date         tanggal `Y-m-d`
     * @param int|null $departmentId ID departemen, atau null untuk global
     */
    private function insertHoliday(string $date, ?int $departmentId): void
    {
        $this->db->table('holidays')->insert([
            'holiday_date'  => $date,
            'name'          => 'Libur ' . $date,
            'type'          => 'national',
            'department_id' => $departmentId,
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Menyisipkan exception approved untuk pegawai 1.
     *
     * @param string      $startDate tanggal mulai `Y-m-d`
     * @param string      $endDate   tanggal selesai `Y-m-d`
     * @param string|null $startTime jam mulai `H:i:s`, atau null untuk seharian
     * @param string|null $endTime   jam selesai `H:i:s`, atau null untuk seharian
     */
    private function insertException(
        string $startDate,
        string $endDate,
        ?string $startTime = null,
        ?string $endTime = null,
    ): void {
        $this->db->table('employee_exceptions')->insert([
            'employee_id'       => 1,
            'exception_type_id' => self::TYPE_SAKIT,
            'start_date'        => $startDate,
            'end_date'          => $endDate,
            'start_time'        => $startTime,
            'end_time'          => $endTime,
            'reason'            => 'Uji T-019',
            'status'            => 'approved',
            'approved_by'       => null,
            'approved_at'       => self::NOW,
            'created_at'        => self::NOW,
        ]);
    }

    /**
     * Menyisipkan satu tap untuk pegawai 1 pada device uji.
     *
     * @param string $punchTime waktu tap `Y-m-d H:i:s`
     */
    private function insertTap(string $punchTime): void
    {
        $this->db->table('raw_logs')->insert([
            'device_id'   => 1,
            'pin'         => '1001',
            'punch_time'  => $punchTime,
            'raw_line'    => $punchTime,
            'employee_id' => 1,
            'received_at' => self::NOW,
        ]);
    }

    /**
     * Memformat waktu opsional untuk pembandingan.
     *
     * @param DateTimeImmutable|null $time waktu, atau null
     *
     * @return string|null waktu `Y-m-d H:i:s`, atau null
     */
    private function format(?DateTimeImmutable $time): ?string
    {
        return $time?->format('Y-m-d H:i:s');
    }
}
