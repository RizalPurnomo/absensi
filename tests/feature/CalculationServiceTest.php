<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CalculationService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\Services;
use DateTimeImmutable;

/**
 * Menguji antrian dan worker kalkulasi kehadiran (T-020).
 *
 * Fixture memakai tanggal tetap Desember 2026. Setiap kasus memeriksa baris
 * `attendance_daily`, isi antrian, penanda `raw_logs.processed_at`, dan audit
 * `calculation_runs` setelah satu batch worker dijalankan.
 *
 * @internal
 */
final class CalculationServiceTest extends CIUnitTestCase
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

    /**
     * Menyiapkan departemen, pegawai, shift, dan device uji.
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
            $this->employeeRow(1, 'E001', '1001', 'active', '2025-01-01'),
            $this->employeeRow(2, 'E002', '1002', 'active', '2025-01-01'),
            $this->employeeRow(3, 'E003', '1003', 'inactive', '2025-01-01'),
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
    }

    /**
     * Worker menulis hasil kalkulasi, menandai tap, dan mencatat audit.
     */
    public function testProcessBatchWritesAttendanceAndAudit(): void
    {
        $this->insertSchedule(1, '2026-12-07');
        $this->insertTap(1, '1001', '2026-12-07 07:55:00');
        $this->insertTap(1, '1001', '2026-12-07 16:05:00');
        $this->service()->enqueue(1, '2026-12-07', CalculationService::REASON_SCHEDULE, $this->now());

        $summary = $this->service()->processBatch(10, new DateTimeImmutable('2026-12-08 09:00:00'));

        self::assertSame(1, $summary->processed);
        self::assertSame(1, $summary->written);
        self::assertSame(0, $summary->skipped);
        self::assertSame(0, $this->countQueue());

        $row = $this->attendanceRow(1, '2026-12-07');
        self::assertNotNull($row);
        self::assertSame(self::SHIFT_PAGI, (int) $row['shift_id']);
        self::assertSame('2026-12-07 08:00:00', (string) $row['shift_start']);
        self::assertSame('2026-12-07 16:00:00', (string) $row['shift_end']);
        self::assertSame('2026-12-07 07:55:00', (string) $row['first_in']);
        self::assertSame('2026-12-07 16:05:00', (string) $row['last_out']);
        self::assertSame(2, (int) $row['punch_count']);
        self::assertSame('HADIR', (string) $row['status']);
        self::assertSame(0, (int) $row['late_minutes']);
        self::assertSame(0, (int) $row['early_leave_minutes']);
        self::assertSame(420, (int) $row['work_minutes']);
        self::assertSame(0, (int) $row['overtime_minutes']);
        self::assertSame('2026-12-08 09:00:00', (string) $row['calculated_at']);
        self::assertSame(2, $this->countProcessedTaps());

        $run = $this->db->table('calculation_runs')->get(1)->getRowArray();
        self::assertNotNull($run);
        self::assertSame('success', (string) $run['status']);
        self::assertSame('cron', (string) $run['triggered_by']);

        /** @var array<string, int> $stats */
        $stats = json_decode((string) $run['stats_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['written']);
    }

    /**
     * Menjalankan ulang pasangan yang sama tidak membuat baris ganda.
     */
    public function testProcessBatchIsIdempotent(): void
    {
        $this->insertSchedule(1, '2026-12-07');
        $this->insertTap(1, '1001', '2026-12-07 08:00:00');
        $this->insertTap(1, '1001', '2026-12-07 16:00:00');

        $this->service()->enqueue(1, '2026-12-07', CalculationService::REASON_SCHEDULE, $this->now());
        $this->service()->processBatch(10, new DateTimeImmutable('2026-12-08 09:00:00'));

        $this->service()->enqueue(1, '2026-12-07', CalculationService::REASON_RAW_LOG, $this->now());
        $this->service()->processBatch(10, new DateTimeImmutable('2026-12-08 09:05:00'));

        self::assertSame(1, $this->db->table('attendance_daily')->countAllResults());
        self::assertSame(0, $this->countQueue());

        $row = $this->attendanceRow(1, '2026-12-07');
        self::assertNotNull($row);
        self::assertSame('HADIR', (string) $row['status']);
        self::assertSame(420, (int) $row['work_minutes']);
    }

    /**
     * Baris terkunci tidak diubah oleh worker.
     */
    public function testLockedRowIsNotOverwritten(): void
    {
        $this->insertSchedule(1, '2026-12-07');
        $this->insertTap(1, '1001', '2026-12-07 07:55:00');
        $this->insertTap(1, '1001', '2026-12-07 16:05:00');
        $this->insertLockedAttendance(1, '2026-12-07', 'ALPHA', 99, 0);
        $this->service()->enqueue(1, '2026-12-07', CalculationService::REASON_HOLIDAY, $this->now());

        $summary = $this->service()->processBatch(10, new DateTimeImmutable('2026-12-08 09:00:00'));

        self::assertSame(1, $summary->processed);
        self::assertSame(0, $summary->written);
        self::assertSame(1, $summary->skipped);
        self::assertSame(0, $this->countQueue());

        $row = $this->attendanceRow(1, '2026-12-07');
        self::assertNotNull($row);
        self::assertSame('ALPHA', (string) $row['status']);
        self::assertSame(99, (int) $row['late_minutes']);
        self::assertSame(0, (int) $row['work_minutes']);
        self::assertSame(1, (int) $row['is_locked']);
    }

    /**
     * Baris override manual tidak diubah oleh worker.
     */
    public function testManualOverrideRowIsNotOverwritten(): void
    {
        $this->insertSchedule(1, '2026-12-07');
        $this->insertTap(1, '1001', '2026-12-07 08:00:00');
        $this->insertOverrideAttendance(1, '2026-12-07', 'INCOMPLETE');
        $this->service()->enqueue(1, '2026-12-07', CalculationService::REASON_EXCEPTION, $this->now());

        $summary = $this->service()->processBatch(10, new DateTimeImmutable('2026-12-08 09:00:00'));

        self::assertSame(0, $summary->written);
        self::assertSame(1, $summary->skipped);

        $row = $this->attendanceRow(1, '2026-12-07');
        self::assertNotNull($row);
        self::assertSame('INCOMPLETE', (string) $row['status']);
        self::assertSame(1, (int) $row['is_manual_override']);
        self::assertSame('Koreksi HR', (string) $row['manual_note']);
    }

    /**
     * Worker lain tidak mengambil pasangan yang sedang dikunci proses lain.
     */
    public function testLockedQueueRowIsSkippedByAnotherWorker(): void
    {
        $this->insertSchedule(1, '2026-12-07');
        $this->insertSchedule(2, '2026-12-07');
        $this->service()->enqueue(1, '2026-12-07', CalculationService::REASON_SCHEDULE, $this->now());
        $this->service()->enqueue(2, '2026-12-07', CalculationService::REASON_SCHEDULE, $this->now());

        $other = Database::connect('tests', false);
        $other->transBegin();
        $other->query('SELECT id FROM calculation_queue WHERE employee_id = 1 FOR UPDATE');

        try {
            $summary = $this->service()->processBatch(1, new DateTimeImmutable('2026-12-08 09:00:00'));
        } finally {
            $other->transRollback();
            $other->close();
        }

        self::assertSame(1, $summary->processed);
        self::assertNotNull($this->attendanceRow(2, '2026-12-07'));
        self::assertNull($this->attendanceRow(1, '2026-12-07'));
        self::assertSame(1, $this->countQueue());
        self::assertSame(1, $this->db->table('calculation_queue')->where('employee_id', 1)->countAllResults());
    }

    /**
     * Pekerjaan malam meng-enqueue H-1 dan hari ini hanya untuk pegawai aktif.
     */
    public function testNightlyEnqueuesActiveEmployeesForYesterdayAndToday(): void
    {
        $count = $this->service()->enqueueNightly(new DateTimeImmutable('2026-12-07 00:10:00'));

        self::assertSame(4, $count);
        self::assertSame(4, $this->countQueue());

        $rows = $this->db->table('calculation_queue')
            ->select('employee_id, work_date, reason')
            ->orderBy('employee_id', 'ASC')
            ->orderBy('work_date', 'ASC')
            ->get()
            ->getResultArray();

        self::assertSame([1, 1, 2, 2], array_map(static fn (array $row): int => (int) $row['employee_id'], $rows));
        self::assertSame(
            ['2026-12-06', '2026-12-07', '2026-12-06', '2026-12-07'],
            array_map(static fn (array $row): string => (string) $row['work_date'], $rows),
        );
        self::assertSame(
            [CalculationService::REASON_NIGHTLY],
            array_values(array_unique(array_map(
                static fn (array $row): string => (string) $row['reason'],
                $rows,
            ))),
        );
    }

    /**
     * `enqueue()` tidak menumpuk pasangan yang sama.
     */
    public function testEnqueueIsIdempotent(): void
    {
        $this->service()->enqueue(1, '2026-12-07', CalculationService::REASON_SCHEDULE, $this->now());
        $this->service()->enqueue(1, '2026-12-07', CalculationService::REASON_HOLIDAY, $this->now());

        self::assertSame(1, $this->countQueue());
    }

    /**
     * Memanggil layanan kalkulasi tanpa memakai instance bersama antar-tes.
     *
     * @return CalculationService layanan baru
     */
    private function service(): CalculationService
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
     * Menghitung baris antrian yang tersisa.
     *
     * @return int jumlah baris `calculation_queue`
     */
    private function countQueue(): int
    {
        return $this->db->table('calculation_queue')->countAllResults();
    }

    /**
     * Menghitung tap yang sudah ditandai diproses.
     *
     * @return int jumlah baris `raw_logs` dengan `processed_at` terisi
     */
    private function countProcessedTaps(): int
    {
        return $this->db->table('raw_logs')->where('processed_at IS NOT NULL', null, false)->countAllResults();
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
     * @param int    $id         ID pegawai
     * @param string $employeeNo nomor pegawai
     * @param string $pin        PIN mesin
     * @param string $status     status pegawai
     * @param string $joinDate   tanggal masuk `Y-m-d`
     *
     * @return array<string, mixed> baris siap insert
     */
    private function employeeRow(
        int $id,
        string $employeeNo,
        string $pin,
        string $status,
        string $joinDate,
    ): array {
        return [
            'id'            => $id,
            'employee_no'   => $employeeNo,
            'pin'           => $pin,
            'name'          => 'Pegawai ' . $employeeNo,
            'department_id' => 1,
            'join_date'     => $joinDate,
            'resign_date'   => null,
            'status'        => $status,
            'created_at'    => self::NOW,
        ];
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

    /**
     * Menyisipkan baris hasil kalkulasi yang terkunci.
     *
     * @param int    $employeeId ID pegawai
     * @param string $workDate   tanggal kerja `Y-m-d`
     * @param string $status     status yang harus dipertahankan
     * @param int    $late       menit terlambat yang harus dipertahankan
     * @param int    $work       menit kerja yang harus dipertahankan
     */
    private function insertLockedAttendance(
        int $employeeId,
        string $workDate,
        string $status,
        int $late,
        int $work,
    ): void {
        $this->db->table('attendance_daily')->insert([
            'employee_id'       => $employeeId,
            'work_date'         => $workDate,
            'shift_id'          => null,
            'status'            => $status,
            'late_minutes'      => $late,
            'work_minutes'      => $work,
            'is_locked'         => 1,
            'calculated_at'     => self::NOW,
            'created_at'        => self::NOW,
        ]);
    }

    /**
     * Menyisipkan baris hasil override manual.
     *
     * @param int    $employeeId ID pegawai
     * @param string $workDate   tanggal kerja `Y-m-d`
     * @param string $status     status yang harus dipertahankan
     */
    private function insertOverrideAttendance(int $employeeId, string $workDate, string $status): void
    {
        $this->db->table('attendance_daily')->insert([
            'employee_id'        => $employeeId,
            'work_date'          => $workDate,
            'shift_id'           => null,
            'status'             => $status,
            'is_manual_override' => 1,
            'manual_note'        => 'Koreksi HR',
            'calculated_at'      => self::NOW,
            'created_at'         => self::NOW,
        ]);
    }
}
