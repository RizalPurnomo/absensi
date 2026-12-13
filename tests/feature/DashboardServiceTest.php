<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\DashboardService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use DateTimeImmutable;

/**
 * Menguji hitungan kartu dashboard (acceptance T-029).
 *
 * Fixture memuat dua departemen, device dengan berbagai waktu terakhir terlihat,
 * seluruh status kehadiran yang relevan, PIN belum terpetakan, dan antrian
 * kalkulasi agar setiap angka dapat dibuktikan berasal dari query yang benar.
 *
 * @internal
 */
final class DashboardServiceTest extends CIUnitTestCase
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
     * Menyiapkan master, device, kehadiran, PIN, dan antrian untuk seluruh tes.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->table('departments')->insertBatch([
            $this->departmentRow(1, 'OPS', 'Operasional'),
            $this->departmentRow(2, 'GDG', 'Gudang'),
        ]);

        $employees = [
            $this->employeeRow(1, 'E001', '1001', 'Andi', 1),
            $this->employeeRow(2, 'E002', '1002', 'Budi', 1),
            $this->employeeRow(3, 'E003', '1003', 'Cici', 1),
            $this->employeeRow(4, 'E004', '1004', 'Dedi', 1),
            $this->employeeRow(5, 'E005', '1005', 'Eka', 1),
            $this->employeeRow(6, 'E006', '1006', 'Fajar', 2),
            $this->employeeRow(7, 'E007', '1007', 'Gita', 2),
        ];
        $this->db->table('employees')->insertBatch($employees);

        $this->db->table('devices')->insertBatch([
            $this->deviceRow(1, 'DEV001', 'active', '2026-12-15 11:56:00'),
            $this->deviceRow(2, 'DEV002', 'active', '2026-12-15 11:54:59'),
            $this->deviceRow(3, 'DEV003', 'active', null),
            $this->deviceRow(4, 'DEV004', 'pending', '2026-12-15 11:59:00'),
            $this->deviceRow(5, 'DEV005', 'disabled', '2026-12-15 11:59:30'),
            $this->deviceRow(6, 'DEV006', 'active', '2026-12-15 11:55:00'),
        ]);

        $this->db->table('attendance_daily')->insertBatch([
            $this->attendanceRow(1, 1, 'HADIR', 0),
            $this->attendanceRow(2, 2, 'HADIR', 15),
            $this->attendanceRow(3, 3, 'ALPHA', 0),
            $this->attendanceRow(4, 4, 'PENDING', 0),
            $this->attendanceRow(5, 5, 'INCOMPLETE', 0),
            $this->attendanceRow(6, 6, 'HADIR', 5),
            $this->attendanceRow(7, 7, 'ALPHA', 0),
        ]);

        $this->db->table('raw_logs')->insertBatch([
            $this->rawLogRow(1, '9001', null),
            $this->rawLogRow(2, '9002', null),
            $this->rawLogRow(3, '1001', 1),
        ]);

        $this->db->table('calculation_queue')->insertBatch([
            $this->queueRow(1, 1),
            $this->queueRow(2, 2),
            $this->queueRow(3, 3),
        ]);
    }

    /**
     * Memastikan kartu operasional menghitung device, PIN, dan antrian.
     */
    public function testSummaryCountsOperationalCards(): void
    {
        $summary = $this->service()->summary($this->now());

        self::assertSame(4, $summary->devicesOnline);
        self::assertSame(2, $summary->devicesOffline);
        self::assertSame(2, $summary->unmappedPins);
        self::assertSame(3, $summary->queuePending);
    }

    /**
     * Memastikan ambang online inklusif pada tepat lima menit.
     */
    public function testDeviceOnlineBoundaryIsInclusive(): void
    {
        $summary = $this->service()->summary($this->now());

        // Device 6 terakhir terlihat tepat 11:55:00 dan tetap terhitung online.
        self::assertSame(4, $summary->devicesOnline);
        self::assertSame(2, $summary->devicesOffline);
    }

    /**
     * Memastikan kartu kehadiran hari ini memakai status dan menit terlambat.
     */
    public function testSummaryCountsTodayAttendance(): void
    {
        $summary = $this->service()->summary($this->now());

        self::assertSame(3, $summary->presentToday);
        self::assertSame(2, $summary->lateToday);
        self::assertSame(2, $summary->absentToday);
        self::assertSame(1, $summary->pendingToday);
    }

    /**
     * Memastikan hitungan kehadiran dapat dibatasi ke satu departemen.
     */
    public function testSummaryScopesAttendanceToDepartment(): void
    {
        $departmentOne = $this->service()->summary($this->now(), 1);
        $departmentTwo = $this->service()->summary($this->now(), 2);
        $withoutDepartment = $this->service()->summary($this->now(), 0);

        self::assertSame(2, $departmentOne->presentToday);
        self::assertSame(1, $departmentOne->lateToday);
        self::assertSame(1, $departmentOne->absentToday);
        self::assertSame(1, $departmentOne->pendingToday);

        self::assertSame(1, $departmentTwo->presentToday);
        self::assertSame(1, $departmentTwo->lateToday);
        self::assertSame(1, $departmentTwo->absentToday);
        self::assertSame(0, $departmentTwo->pendingToday);

        self::assertSame(0, $withoutDepartment->presentToday);
        self::assertSame(0, $withoutDepartment->lateToday);
        self::assertSame(0, $withoutDepartment->absentToday);
        self::assertSame(0, $withoutDepartment->pendingToday);
    }

    /**
     * Memastikan dashboard tetap selesai di bawah dua detik pada data besar.
     */
    public function testSummaryCompletesWithinTwoSeconds(): void
    {
        $devices    = [];
        $employees  = [];
        $attendance = [];
        $rawLogs    = [];
        $queue      = [];

        for ($index = 1; $index <= 100; $index++) {
            $devices[] = $this->deviceRow(1000 + $index, sprintf('PERF%03d', $index), 'active', '2026-12-15 11:59:00');
        }

        for ($index = 1; $index <= 1000; $index++) {
            $employeeId = 1000 + $index;
            $employees[] = $this->employeeRow(
                $employeeId,
                sprintf('P%04d', $index),
                (string) (2000 + $index),
                'Pegawai ' . $index,
                1,
            );
            $attendance[] = $this->attendanceRow($employeeId, $employeeId, 'HADIR', 0);
            $rawLogs[]    = $this->rawLogRow(10000 + $index, (string) (7000 + $index), null);
            $queue[]      = $this->queueRow($employeeId, $employeeId);
        }

        $this->db->table('devices')->insertBatch($devices);
        $this->db->table('employees')->insertBatch($employees);
        $this->db->table('attendance_daily')->insertBatch($attendance);
        $this->db->table('raw_logs')->insertBatch($rawLogs);
        $this->db->table('calculation_queue')->insertBatch($queue);

        $started = microtime(true);
        $summary = $this->service()->summary($this->now());
        $elapsed = microtime(true) - $started;

        self::assertSame(1003, $summary->presentToday);
        self::assertSame(1003, $summary->queuePending);
        self::assertLessThan(2.0, $elapsed, 'Dashboard melebihi 2 detik pada data besar.');
    }

    /**
     * Memanggil layanan dashboard tanpa instance bersama antar-tes.
     *
     * @return DashboardService layanan baru
     */
    private function service(): DashboardService
    {
        return Services::dashboardService(false);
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
     * Membuat baris device uji.
     *
     * @param int         $id         ID device
     * @param string      $serial     serial number
     * @param string      $status     status siklus hidup
     * @param string|null $lastSeenAt waktu terakhir terlihat, atau null
     *
     * @return array<string, mixed> baris siap insert
     */
    private function deviceRow(int $id, string $serial, string $status, ?string $lastSeenAt): array
    {
        return [
            'id'            => $id,
            'serial_number' => $serial,
            'name'          => 'Mesin ' . $serial,
            'status'        => $status,
            'last_seen_at'  => $lastSeenAt,
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Membuat baris kehadiran uji pada tanggal acuan.
     *
     * @param int    $id          ID baris
     * @param int    $employeeId  ID pegawai
     * @param string $status      status kehadiran
     * @param int    $lateMinutes menit terlambat
     *
     * @return array<string, mixed> baris siap insert
     */
    private function attendanceRow(int $id, int $employeeId, string $status, int $lateMinutes): array
    {
        return [
            'id'            => $id,
            'employee_id'   => $employeeId,
            'work_date'     => '2026-12-15',
            'status'        => $status,
            'late_minutes'  => $lateMinutes,
            'calculated_at' => self::NOW,
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Membuat baris log tap uji.
     *
     * @param int      $id         ID log
     * @param string   $pin        PIN mesin
     * @param int|null $employeeId ID pegawai hasil pemetaan, atau null
     * @param int      $deviceId   ID device
     *
     * @return array<string, mixed> baris siap insert
     */
    private function rawLogRow(int $id, string $pin, ?int $employeeId, int $deviceId = 1): array
    {
        return [
            'id'          => $id,
            'device_id'   => $deviceId,
            'pin'         => $pin,
            'punch_time'  => '2026-12-15 08:00:00',
            'raw_line'    => $pin . "\t2026-12-15 08:00:00",
            'employee_id' => $employeeId,
            'received_at' => self::NOW,
        ];
    }

    /**
     * Membuat baris antrian kalkulasi uji.
     *
     * @param int $id         ID antrian
     * @param int $employeeId ID pegawai
     *
     * @return array<string, mixed> baris siap insert
     */
    private function queueRow(int $id, int $employeeId): array
    {
        return [
            'id'          => $id,
            'employee_id' => $employeeId,
            'work_date'   => '2026-12-15',
            'reason'      => 'manual',
            'created_at'  => self::NOW,
        ];
    }
}
