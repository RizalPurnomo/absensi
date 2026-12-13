<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Menguji halaman dashboard melalui pipeline HTTP (acceptance T-029).
 *
 * Fixture memuat dua departemen agar cakupan supervisor dapat dibuktikan,
 * device dengan status online/offline, PIN belum terpetakan, antrian kalkulasi,
 * dan kehadiran pada tanggal berjalan.
 *
 * @internal
 */
final class DashboardControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Tanggal hari ini pada zona aplikasi. */
    private string $today;

    /** Waktu acuan sekarang pada zona aplikasi. */
    private DateTimeImmutable $now;

    /**
     * Menyiapkan data dashboard pada tanggal berjalan.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->now   = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
        $this->today = $this->now->format('Y-m-d');

        $this->db->table('departments')->insertBatch([
            $this->departmentRow(1, 'OPS', 'Operasional'),
            $this->departmentRow(2, 'GDG', 'Gudang'),
        ]);

        $this->db->table('employees')->insertBatch([
            $this->employeeRow(1, 'E001', '1001', 'Andi', 1),
            $this->employeeRow(2, 'E002', '1002', 'Budi', 1),
            $this->employeeRow(3, 'E003', '1003', 'Cici', 1),
            $this->employeeRow(4, 'E004', '1004', 'Dedi', 2),
            $this->employeeRow(5, 'E005', '1005', 'Eka', 2),
            $this->employeeRow(6, 'E006', '1006', 'Fajar', 2),
        ]);

        $this->db->table('devices')->insertBatch([
            $this->deviceRow(1, 'DEV001', 'active', $this->now->modify('-1 minute')),
            $this->deviceRow(2, 'DEV002', 'active', $this->now->modify('-2 minutes')),
            $this->deviceRow(3, 'DEV003', 'active', $this->now->modify('-10 minutes')),
        ]);

        $this->db->table('attendance_daily')->insertBatch([
            $this->attendanceRow(1, 1, 'HADIR', 0),
            $this->attendanceRow(2, 2, 'HADIR', 10),
            $this->attendanceRow(3, 3, 'ALPHA', 0),
            $this->attendanceRow(4, 4, 'HADIR', 0),
            $this->attendanceRow(5, 5, 'HADIR', 5),
            $this->attendanceRow(6, 6, 'PENDING', 0),
        ]);

        $this->db->table('raw_logs')->insertBatch([
            $this->rawLogRow(1, '9001', null),
            $this->rawLogRow(2, '9002', null),
            $this->rawLogRow(3, '1001', 1),
        ]);

        $this->db->table('calculation_queue')->insertBatch([
            $this->queueRow(1, 1),
            $this->queueRow(2, 2),
        ]);
    }

    /**
     * Membersihkan sesi setelah setiap pengujian.
     */
    protected function tearDown(): void
    {
        $_SESSION = [];

        parent::tearDown();
    }

    /**
     * Memastikan tamu diarahkan ke halaman login sebelum dashboard dibuka.
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('/')->assertRedirectTo('/login');
    }

    /**
     * Memastikan seluruh role yang sah dapat membuka dashboard.
     */
    public function testAllRolesCanOpenDashboard(): void
    {
        $this->getWithSession('/', 'admin')->assertStatus(200);
        $this->getWithSession('/', 'hr')->assertStatus(200);
        $this->getWithSession('/', 'supervisor', 1)->assertStatus(200);
    }

    /**
     * Memastikan admin melihat seluruh angka dari query yang sebenarnya.
     */
    public function testAdminSeesAllDashboardCounts(): void
    {
        $result = $this->getWithSession('/', 'admin');

        $result->assertStatus(200);
        $result->assertSee('Ringkasan Operasional');
        $result->assertSee('Kehadiran Hari Ini');
        $result->assertSee('Device Online: 2');
        $result->assertSee('Device Offline: 1');
        $result->assertSee('PIN Belum Terdaftar: 2');
        $result->assertSee('Antrian Kalkulasi: 2');
        $result->assertSee('Hadir: 4');
        $result->assertSee('Terlambat: 2');
        $result->assertSee('Alpha: 1');
        $result->assertSee('Pending: 1');
    }

    /**
     * Memastikan supervisor hanya menerima hitungan kehadiran departemennya.
     */
    public function testSupervisorSeesOnlyOwnDepartmentAttendance(): void
    {
        $result = $this->getWithSession('/', 'supervisor', 1);

        $result->assertStatus(200);
        $result->assertSee('Hadir: 2');
        $result->assertSee('Terlambat: 1');
        $result->assertSee('Alpha: 1');
        $result->assertSee('Pending: 0');
        $result->assertDontSee('Hadir: 4');
        $result->assertDontSee('Pending: 1');
    }

    /**
     * Memastikan tautan aksi hanya tampil untuk role yang berhak membukanya.
     */
    public function testActionLinksFollowRolePermissions(): void
    {
        $admin = $this->getWithSession('/', 'admin');
        $admin->assertSee('/devices');
        $admin->assertSee('/calculate');

        $hr = $this->getWithSession('/', 'hr');
        $hr->assertDontSee('/devices');
        $hr->assertSee('/calculate');

        $supervisor = $this->getWithSession('/', 'supervisor', 1);
        $supervisor->assertDontSee('/devices');
        $supervisor->assertDontSee('/calculate');
    }

    /**
     * Memastikan dashboard dirender di bawah dua detik.
     */
    public function testDashboardRendersWithinTwoSeconds(): void
    {
        $started = microtime(true);
        $result  = $this->getWithSession('/', 'admin');
        $elapsed = microtime(true) - $started;

        $result->assertStatus(200);
        self::assertLessThan(2.0, $elapsed, 'Dashboard melebihi 2 detik.');
    }

    /**
     * Mengirim GET dengan sesi pengguna tertentu.
     *
     * @param string   $path         path tujuan
     * @param string   $role         role pengguna uji
     * @param int|null $departmentId ID departemen pengguna, atau null
     *
     * @return TestResponse respons hasil request
     */
    private function getWithSession(string $path, string $role, ?int $departmentId = null): TestResponse
    {
        return $this->withSession($this->authSession($role, $departmentId))->get($path);
    }

    /**
     * Membuat isi sesi pengguna yang sudah login.
     *
     * @param string   $role         role pengguna uji
     * @param int|null $departmentId ID departemen pengguna, atau null
     *
     * @return array<string, mixed> data sesi pengguna
     */
    private function authSession(string $role, ?int $departmentId = null): array
    {
        return [
            AuthService::SESSION_KEY => [
                'id'                   => 1,
                'username'             => $role,
                'name'                 => ucfirst($role) . ' Uji',
                'role'                 => $role,
                'department_id'        => $departmentId,
                'must_change_password' => false,
            ],
        ];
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
            'created_at' => $this->now->format('Y-m-d H:i:s'),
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
            'created_at'    => $this->now->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Membuat baris device uji.
     *
     * @param int               $id         ID device
     * @param string            $serial     serial number
     * @param string            $status     status siklus hidup
     * @param DateTimeImmutable $lastSeenAt waktu terakhir terlihat
     *
     * @return array<string, mixed> baris siap insert
     */
    private function deviceRow(int $id, string $serial, string $status, DateTimeImmutable $lastSeenAt): array
    {
        return [
            'id'            => $id,
            'serial_number' => $serial,
            'name'          => 'Mesin ' . $serial,
            'status'        => $status,
            'last_seen_at'  => $lastSeenAt->format('Y-m-d H:i:s'),
            'created_at'    => $this->now->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Membuat baris kehadiran uji pada tanggal berjalan.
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
            'work_date'     => $this->today,
            'status'        => $status,
            'late_minutes'  => $lateMinutes,
            'calculated_at' => $this->now->format('Y-m-d H:i:s'),
            'created_at'    => $this->now->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Membuat baris log tap uji.
     *
     * @param int      $id         ID log
     * @param string   $pin        PIN mesin
     * @param int|null $employeeId ID pegawai hasil pemetaan, atau null
     *
     * @return array<string, mixed> baris siap insert
     */
    private function rawLogRow(int $id, string $pin, ?int $employeeId): array
    {
        return [
            'id'          => $id,
            'device_id'   => 1,
            'pin'         => $pin,
            'punch_time'  => $this->today . ' 08:00:00',
            'raw_line'    => $pin . "\t" . $this->today . ' 08:00:00',
            'employee_id' => $employeeId,
            'received_at' => $this->now->format('Y-m-d H:i:s'),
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
            'work_date'   => $this->today,
            'reason'      => 'manual',
            'created_at'  => $this->now->format('Y-m-d H:i:s'),
        ];
    }
}
