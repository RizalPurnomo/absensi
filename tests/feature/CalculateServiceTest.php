<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Attendance\AttendanceOverrideResult;
use App\Domain\Attendance\PayrollPeriodResult;
use App\Domain\Attendance\PeriodRange;
use App\Services\CalculateService;
use App\Services\CalculationService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use DateTimeImmutable;

/**
 * Menguji aturan halaman Calculate: hitung ulang manual, override + audit,
 * serta kunci/buka kunci periode payroll (T-022).
 *
 * Fixture memakai Desember 2026 dan memeriksa baris `attendance_daily`,
 * `calculation_queue`, `payroll_periods`, dan `audit_logs` setelah tiap aksi.
 *
 * @internal
 */
final class CalculateServiceTest extends CIUnitTestCase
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

    /** ID device pada fixture. */
    private const DEVICE_ID = 1;

    /** ID pengguna admin pada fixture. */
    private const ADMIN_ID = 1;

    /** ID pengguna HR pada fixture. */
    private const HR_ID = 2;

    /**
     * Menyiapkan departemen, pegawai, shift, device, dan pengguna uji.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->table('departments')->insertBatch([
            ['id' => 1, 'parent_id' => null, 'code' => 'OPS', 'name' => 'Operasional', 'created_at' => self::NOW],
            ['id' => 2, 'parent_id' => null, 'code' => 'FIN', 'name' => 'Keuangan', 'created_at' => self::NOW],
        ]);

        $this->db->table('employees')->insertBatch([
            $this->employeeRow(1, 'E001', '1001', 'active', '2025-01-01', null, 1),
            $this->employeeRow(2, 'E002', '1002', 'active', '2026-12-10', null, 1),
            $this->employeeRow(3, 'E003', '1003', 'inactive', '2025-01-01', null, 2),
            $this->employeeRow(4, 'E004', '1004', 'active', '2020-01-01', '2026-11-30', 1),
            $this->employeeRow(5, 'E005', '1005', 'active', '2020-01-01', null, 2),
            $this->employeeRow(6, 'E006', '1006', 'active', '2026-12-02', null, 1),
        ]);

        $this->db->table('shifts')->insert([
            'id'                        => self::SHIFT_PAGI,
            'code'                      => 'PAGI',
            'name'                      => 'Shift Pagi',
            'start_time'                => '08:00:00',
            'end_time'                  => '16:00:00',
            'is_overnight'              => 0,
            'checkin_open_before_min'   => 180,
            'checkout_close_after_min'  => 360,
            'late_tolerance_min'        => 10,
            'early_leave_tolerance_min' => 0,
            'break_start'               => '12:00:00',
            'break_duration_min'        => 60,
            'min_work_min'              => 0,
            'overtime_min_min'          => 30,
            'overtime_step_min'         => 30,
            'is_active'                 => 1,
            'created_at'                => self::NOW,
        ]);

        $this->db->table('devices')->insert([
            'id'            => self::DEVICE_ID,
            'serial_number' => 'TEST0001',
            'name'          => 'Mesin Uji',
            'timezone'      => 'Asia/Jakarta',
            'status'        => 'active',
            'created_at'    => self::NOW,
        ]);

        $this->db->table('users')->insertBatch([
            $this->userRow(self::ADMIN_ID, 'admin', 'admin'),
            $this->userRow(self::HR_ID, 'hr', 'hr'),
        ]);
    }

    /**
     * Enqueue manual hanya memasukkan pegawai aktif dan tanggal dalam masa kerja.
     */
    public function testEnqueuePeriodOnlyIncludesActiveEmployeesWithinEmployment(): void
    {
        $period = PeriodRange::fromStrings('2026-12-01', '2026-12-03');
        self::assertNotNull($period);

        $count = $this->service()->enqueuePeriod($period, null, $this->now());

        self::assertSame(8, $count);
        self::assertSame(8, $this->db->table('calculation_queue')->countAllResults());

        $rows = $this->db->table('calculation_queue')
            ->select('employee_id, work_date, reason')
            ->orderBy('employee_id', 'ASC')
            ->orderBy('work_date', 'ASC')
            ->get()
            ->getResultArray();

        self::assertSame(
            [1, 1, 1, 5, 5, 5, 6, 6],
            array_map(static fn (array $row): int => (int) $row['employee_id'], $rows),
        );
        self::assertSame(
            ['2026-12-01', '2026-12-02', '2026-12-03'],
            array_values(array_filter(
                array_map(
                    static fn (array $row): string => (string) $row['work_date'],
                    array_filter($rows, static fn (array $row): bool => (int) $row['employee_id'] === 1),
                ),
            )),
        );
        self::assertSame(
            [CalculateService::REASON_MANUAL],
            array_values(array_unique(array_map(
                static fn (array $row): string => (string) $row['reason'],
                $rows,
            ))),
        );
        self::assertSame(0, $this->db->table('calculation_queue')->where('employee_id', 2)->countAllResults());
        self::assertSame(0, $this->db->table('calculation_queue')->where('employee_id', 4)->countAllResults());
    }

    /**
     * Override menyimpan status/menit, menandai manual, dan mencatat audit.
     */
    public function testOverrideSavesRowAndWritesAudit(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING');

        $result = $this->service()->override(
            1,
            '2026-12-01',
            [
                'status'              => 'HADIR',
                'late_minutes'        => '15',
                'early_leave_minutes' => '',
                'work_minutes'        => '420',
                'overtime_minutes'    => '',
                'manual_note'         => 'Koreksi HR',
            ],
            self::HR_ID,
            '127.0.0.1',
            $this->now(),
        );

        self::assertSame(AttendanceOverrideResult::Saved, $result);

        $row = $this->attendanceRow(1, '2026-12-01');
        self::assertNotNull($row);
        self::assertSame('HADIR', (string) $row['status']);
        self::assertSame(15, (int) $row['late_minutes']);
        self::assertSame(420, (int) $row['work_minutes']);
        self::assertSame('Koreksi HR', (string) $row['manual_note']);
        self::assertSame(1, (int) $row['is_manual_override']);
        self::assertSame(0, (int) $row['is_locked']);

        $audit = $this->db->table('audit_logs')->get(1)->getRowArray();
        self::assertNotNull($audit);
        self::assertSame('attendance_override', (string) $audit['action']);
        self::assertSame('attendance_daily', (string) $audit['entity']);
        self::assertSame((string) $row['id'], (string) $audit['entity_id']);
        self::assertSame(self::HR_ID, (int) $audit['user_id']);
        self::assertSame('127.0.0.1', (string) $audit['ip_address']);

        /** @var array<string, mixed> $old */
        $old = json_decode((string) $audit['old_values'], true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $new */
        $new = json_decode((string) $audit['new_values'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('PENDING', $old['status']);
        self::assertSame('HADIR', $new['status']);
        self::assertSame(15, $new['late_minutes']);
        self::assertSame(1, $new['is_manual_override']);
    }

    /**
     * Override menolak baris terkunci dan baris yang tidak ditemukan.
     */
    public function testOverrideRejectsLockedAndMissingRows(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING', 1);

        $locked = $this->service()->override(
            1,
            '2026-12-01',
            ['status' => 'HADIR', 'manual_note' => 'Koreksi HR'],
            self::HR_ID,
            null,
            $this->now(),
        );

        self::assertSame(AttendanceOverrideResult::Locked, $locked);
        self::assertSame('PENDING', (string) ($this->attendanceRow(1, '2026-12-01')['status'] ?? ''));
        self::assertSame(0, $this->db->table('audit_logs')->countAllResults());

        $missing = $this->service()->override(
            1,
            '2026-12-02',
            ['status' => 'HADIR', 'manual_note' => 'Koreksi HR'],
            self::HR_ID,
            null,
            $this->now(),
        );

        self::assertSame(AttendanceOverrideResult::NotFound, $missing);
    }

    /**
     * Override mewajibkan catatan, menolak menit tidak sah, dan menolak form kosong.
     */
    public function testOverrideValidatesNoteMinutesAndChanges(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING');

        $noNote = $this->service()->override(
            1,
            '2026-12-01',
            ['status' => 'HADIR', 'manual_note' => '   '],
            self::HR_ID,
            null,
            $this->now(),
        );
        self::assertSame(AttendanceOverrideResult::NoteRequired, $noNote);

        $badMinutes = $this->service()->override(
            1,
            '2026-12-01',
            ['status' => '', 'late_minutes' => '-5', 'manual_note' => 'Koreksi HR'],
            self::HR_ID,
            null,
            $this->now(),
        );
        self::assertSame(AttendanceOverrideResult::InvalidMinutes, $badMinutes);

        $noChanges = $this->service()->override(
            1,
            '2026-12-01',
            ['status' => '', 'late_minutes' => '', 'manual_note' => 'Koreksi HR'],
            self::HR_ID,
            null,
            $this->now(),
        );
        self::assertSame(AttendanceOverrideResult::NoChanges, $noChanges);

        self::assertSame('PENDING', (string) ($this->attendanceRow(1, '2026-12-01')['status'] ?? ''));
        self::assertSame(0, $this->db->table('audit_logs')->countAllResults());
    }

    /**
     * Periode dengan baris INCOMPLETE/PENDING tidak dapat dikunci tanpa paksa.
     */
    public function testLockIsBlockedByPendingRows(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING');
        $this->insertAttendance(1, '2026-12-02', 'INCOMPLETE');

        $period = PeriodRange::fromStrings('2026-12-01', '2026-12-03');
        self::assertNotNull($period);

        $result = $this->service()->lockPeriod(
            $period,
            self::ADMIN_ID,
            'admin',
            false,
            '',
            null,
            $this->now(),
        );

        self::assertSame(PayrollPeriodResult::BlockedByPending, $result);
        self::assertSame(0, $this->db->table('payroll_periods')->countAllResults());
        self::assertSame(0, $this->db->table('attendance_daily')->where('is_locked', 1)->countAllResults());
        self::assertSame(0, $this->db->table('audit_logs')->countAllResults());
    }

    /**
     * Kunci paksa hanya untuk admin dan wajib disertai catatan tertulis.
     */
    public function testForceLockRequiresAdminAndNote(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING');

        $period = PeriodRange::fromStrings('2026-12-01', '2026-12-03');
        self::assertNotNull($period);

        $hr = $this->service()->lockPeriod(
            $period,
            self::HR_ID,
            'hr',
            true,
            'Disetujui HR',
            null,
            $this->now(),
        );
        self::assertSame(PayrollPeriodResult::Forbidden, $hr);

        $noNote = $this->service()->lockPeriod(
            $period,
            self::ADMIN_ID,
            'admin',
            true,
            '  ',
            null,
            $this->now(),
        );
        self::assertSame(PayrollPeriodResult::NoteRequired, $noNote);

        self::assertSame(0, $this->db->table('payroll_periods')->countAllResults());
        self::assertSame(0, $this->db->table('attendance_daily')->where('is_locked', 1)->countAllResults());
    }

    /**
     * Admin dapat memaksa kunci dengan catatan dan seluruh baris periode terkunci.
     */
    public function testAdminCanForceLockWithNote(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING');
        $this->insertAttendance(1, '2026-12-02', 'HADIR');

        $period = PeriodRange::fromStrings('2026-12-01', '2026-12-03');
        self::assertNotNull($period);

        $result = $this->service()->lockPeriod(
            $period,
            self::ADMIN_ID,
            'admin',
            true,
            'Disetujui admin untuk payroll',
            '10.0.0.1',
            $this->now(),
        );

        self::assertSame(PayrollPeriodResult::Locked, $result);

        $payroll = $this->db->table('payroll_periods')->get(1)->getRowArray();
        self::assertNotNull($payroll);
        self::assertSame(self::ADMIN_ID, (int) $payroll['locked_by']);
        self::assertSame(self::NOW, (string) $payroll['locked_at']);
        self::assertSame(2, $this->db->table('attendance_daily')->where('is_locked', 1)->countAllResults());

        $audit = $this->db->table('audit_logs')->where('action', 'payroll_lock')->get(1)->getRowArray();
        self::assertNotNull($audit);

        /** @var array<string, mixed> $new */
        $new = json_decode((string) $audit['new_values'], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($new['forced']);
        self::assertSame('Disetujui admin untuk payroll', $new['note']);
        self::assertSame(2, $new['locked_rows']);

        $again = $this->service()->lockPeriod(
            $period,
            self::ADMIN_ID,
            'admin',
            false,
            '',
            null,
            $this->now(),
        );
        self::assertSame(PayrollPeriodResult::AlreadyLocked, $again);
    }

    /**
     * Baris yang terkunci lewat halaman Calculate tidak berubah oleh hitung ulang.
     */
    public function testLockedRowsRemainUnchangedAfterRecalculation(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'ALPHA');
        $this->insertSchedule(1, '2026-12-01');
        $this->insertTap(1, '1001', '2026-12-01 07:55:00');
        $this->insertTap(1, '1001', '2026-12-01 16:05:00');

        $period = PeriodRange::fromStrings('2026-12-01', '2026-12-01');
        self::assertNotNull($period);

        $result = $this->service()->lockPeriod(
            $period,
            self::ADMIN_ID,
            'admin',
            false,
            '',
            null,
            $this->now(),
        );
        self::assertSame(PayrollPeriodResult::Locked, $result);

        $this->calculation()->enqueue(1, '2026-12-01', CalculationService::REASON_SCHEDULE, $this->now());
        $summary = $this->calculation()->processBatch(10, new DateTimeImmutable('2026-12-02 09:00:00'));

        self::assertSame(1, $summary->processed);
        self::assertSame(0, $summary->written);
        self::assertSame(1, $summary->skipped);

        $row = $this->attendanceRow(1, '2026-12-01');
        self::assertNotNull($row);
        self::assertSame('ALPHA', (string) $row['status']);
        self::assertSame(1, (int) $row['is_locked']);
    }

    /**
     * Membuka kunci hanya boleh oleh admin dan mencatat audit.
     */
    public function testUnlockIsAdminOnlyAndAudited(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'HADIR');

        $period = PeriodRange::fromStrings('2026-12-01', '2026-12-03');
        self::assertNotNull($period);

        $this->service()->lockPeriod($period, self::ADMIN_ID, 'admin', false, '', null, $this->now());
        $periodId = (int) $this->db->table('payroll_periods')->get(1)->getRowArray()['id'];

        $hr = $this->service()->unlockPeriod($periodId, self::HR_ID, 'hr', null, $this->now());
        self::assertSame(PayrollPeriodResult::Forbidden, $hr);
        self::assertSame(1, $this->db->table('attendance_daily')->where('is_locked', 1)->countAllResults());

        $admin = $this->service()->unlockPeriod($periodId, self::ADMIN_ID, 'admin', null, $this->now());
        self::assertSame(PayrollPeriodResult::Unlocked, $admin);

        $payroll = $this->db->table('payroll_periods')->where('id', $periodId)->get(1)->getRowArray();
        self::assertNotNull($payroll);
        self::assertNull($payroll['locked_at']);
        self::assertNull($payroll['locked_by']);
        self::assertSame(0, $this->db->table('attendance_daily')->where('is_locked', 1)->countAllResults());

        $audit = $this->db->table('audit_logs')->where('action', 'payroll_unlock')->get(1)->getRowArray();
        self::assertNotNull($audit);
        self::assertSame(self::ADMIN_ID, (int) $audit['user_id']);

        $again = $this->service()->unlockPeriod($periodId, self::ADMIN_ID, 'admin', null, $this->now());
        self::assertSame(PayrollPeriodResult::AlreadyUnlocked, $again);
    }

    /**
     * Ringkasan halaman memuat baris koreksi dan peringatan pegawai tanpa jadwal.
     */
    public function testOverviewListsCorrectionsAndEmployeesWithoutSchedule(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING');
        $this->insertAttendance(1, '2026-12-02', 'INCOMPLETE');
        $this->insertAttendance(1, '2026-12-03', 'HADIR');
        $this->insertSchedule(1, '2026-12-01');

        $period = PeriodRange::fromStrings('2026-12-01', '2026-12-03');
        self::assertNotNull($period);

        $overview = $this->service()->overview($period, null, 1, 10);

        self::assertSame(2, $overview['totalCorrections']);
        self::assertCount(2, $overview['corrections']);
        self::assertSame(2, $overview['pendingCount']);
        self::assertCount(2, $overview['departments']);

        $withoutScheduleIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            $overview['withoutSchedule'],
        );

        self::assertContains(5, $withoutScheduleIds);
        self::assertContains(6, $withoutScheduleIds);
        self::assertNotContains(1, $withoutScheduleIds);
        self::assertNotContains(3, $withoutScheduleIds);
    }

    /**
     * Memanggil layanan Calculate tanpa instance bersama antar-tes.
     *
     * @return CalculateService layanan baru
     */
    private function service(): CalculateService
    {
        return Services::calculateService(false);
    }

    /**
     * Memanggil worker kalkulasi tanpa instance bersama antar-tes.
     *
     * @return CalculationService layanan baru
     */
    private function calculation(): CalculationService
    {
        return Services::calculationService(false);
    }

    /**
     * Membuat waktu acuan data uji.
     *
     * @return DateTimeImmutable waktu `2026-12-01 00:00:00`
     */
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }

    /**
     * Mengambil baris `attendance_daily` satu pasangan.
     *
     * @param int    $employeeId ID pegawai
     * @param string $workDate   tanggal kerja `Y-m-d`
     *
     * @return array<string, mixed>|null baris hasil kalkulasi, atau null
     */
    private function attendanceRow(int $employeeId, string $workDate): ?array
    {
        $row = $this->db->table('attendance_daily')
            ->where('employee_id', $employeeId)
            ->where('work_date', $workDate)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Membuat baris pegawai uji.
     *
     * @param int         $id         ID pegawai
     * @param string      $employeeNo nomor pegawai
     * @param string      $pin        PIN mesin
     * @param string      $status     status pegawai
     * @param string      $joinDate   tanggal masuk `Y-m-d`
     * @param string|null $resignDate tanggal keluar `Y-m-d`, atau null
     * @param int         $departmentId ID departemen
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
        int $departmentId,
    ): array {
        return [
            'id'            => $id,
            'employee_no'   => $employeeNo,
            'pin'           => $pin,
            'name'          => 'Pegawai ' . $employeeNo,
            'department_id' => $departmentId,
            'join_date'     => $joinDate,
            'resign_date'   => $resignDate,
            'status'        => $status,
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Membuat baris pengguna uji.
     *
     * @param int    $id       ID pengguna
     * @param string $username nama pengguna
     * @param string $role     role pengguna
     *
     * @return array<string, mixed> baris siap insert
     */
    private function userRow(int $id, string $username, string $role): array
    {
        return [
            'id'            => $id,
            'username'      => $username,
            'password_hash' => 'x',
            'name'          => ucfirst($role) . ' Uji',
            'role'          => $role,
            'department_id' => null,
            'is_active'     => 1,
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Menyisipkan baris kehadiran dengan status tertentu.
     *
     * @param int    $employeeId ID pegawai
     * @param string $workDate   tanggal kerja `Y-m-d`
     * @param string $status     status kehadiran
     * @param int    $isLocked   penanda terkunci (0/1)
     */
    private function insertAttendance(int $employeeId, string $workDate, string $status, int $isLocked = 0): void
    {
        $this->db->table('attendance_daily')->insert([
            'employee_id'   => $employeeId,
            'work_date'     => $workDate,
            'status'        => $status,
            'is_locked'     => $isLocked,
            'calculated_at' => self::NOW,
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Menyisipkan jadwal shift pagi satu tanggal.
     *
     * @param int    $employeeId ID pegawai
     * @param string $date       tanggal kerja `Y-m-d`
     */
    private function insertSchedule(int $employeeId, string $date): void
    {
        $this->db->table('schedules')->insert([
            'employee_id'      => $employeeId,
            'work_date'        => $date,
            'shift_id'         => self::SHIFT_PAGI,
            'override_holiday' => 0,
            'source'           => 'manual',
            'created_at'       => self::NOW,
        ]);
    }

    /**
     * Menyisipkan satu tap mentah.
     *
     * @param int    $employeeId ID pegawai
     * @param string $pin        PIN mesin
     * @param string $punchTime  waktu tap `Y-m-d H:i:s`
     */
    private function insertTap(int $employeeId, string $pin, string $punchTime): void
    {
        $this->db->table('raw_logs')->insert([
            'device_id'   => self::DEVICE_ID,
            'pin'         => $pin,
            'punch_time'  => $punchTime,
            'raw_line'    => $punchTime,
            'employee_id' => $employeeId,
            'received_at' => self::NOW,
        ]);
    }
}
