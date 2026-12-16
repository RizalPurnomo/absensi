<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use App\Services\CalculationService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use CodeIgniter\Test\TestResponse;
use Config\Services;

/**
 * Menguji halaman Pegawai Mesin dan aksi pemetaan/pembuatan pegawai (T-033).
 *
 * Aturan bisnis: docs/TASKS.md T-033, docs/ADMS_PROTOCOL.md §5.5.1, dan
 * docs/PRD.md FR-MD-2.
 *
 * @internal
 */
final class DeviceUserControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Waktu acuan data uji. */
    private const NOW = '2026-11-01 00:00:00';

    /**
     * Menyiapkan departemen, pegawai, device, dan cache untuk seluruh tes.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Services::injectMock('cache', new MockCache());

        $this->db->table('departments')->insertBatch([
            [
                'id'         => 1,
                'parent_id'  => null,
                'code'       => 'OPS',
                'name'       => 'Operasional',
                'created_at' => self::NOW,
            ],
            [
                'id'         => 2,
                'parent_id'  => null,
                'code'       => 'HRD',
                'name'       => 'Sumber Daya Manusia',
                'created_at' => self::NOW,
            ],
        ]);

        $this->db->table('employees')->insertBatch([
            $this->employeeRow(5, 'E005', '1001', 'Pegawai Lima'),
            $this->employeeRow(6, 'E006', '2002', 'Pegawai Enam'),
        ]);

        $this->db->table('devices')->insertBatch([
            $this->deviceRow(1, 'DEV001', 'Mesin Utama'),
            $this->deviceRow(2, 'DEV002', 'Mesin Cabang'),
        ]);
    }

    /**
     * Memastikan tamu diarahkan ke halaman login.
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('devices/users')->assertRedirectTo('/login');
    }

    /**
     * Memastikan hanya admin yang dapat membuka halaman Pegawai Mesin.
     */
    public function testNonAdminIsForbidden(): void
    {
        $this->getWithSession('devices/users', 'hr')->assertStatus(403);
        $this->getWithSession('devices/users', 'supervisor')->assertStatus(403);
    }

    /**
     * Memastikan daftar menampilkan relasi mesin/pegawai dan mendukung filter.
     */
    public function testAdminSeesMachineUsersWithFilters(): void
    {
        $this->insertDeviceUser(1, 1, '9999', 'Budi Mesin', null);
        $this->insertDeviceUser(2, 1, '1001', 'Budi', 5);
        $this->insertDeviceUser(3, 2, '8888', 'Sari', null);

        $all = $this->getWithSession('devices/users', 'admin');

        $all->assertStatus(200);
        $all->assertSee('Pegawai Mesin');
        $all->assertSee('Kirim semua nama');
        $all->assertSee('Kirim nama');
        $all->assertSee('9999');
        $all->assertSee('Budi Mesin');
        $all->assertSee('Sari');
        $all->assertSee('Pegawai Lima');
        $all->assertSee('3 baris ditemukan');

        $unmapped = $this->getWithSession('devices/users?status=unmapped', 'admin');

        $unmapped->assertStatus(200);
        $unmapped->assertSee('9999');
        $unmapped->assertSee('8888');
        $unmapped->assertSee('2 baris ditemukan');

        $mapped = $this->getWithSession('devices/users?status=mapped', 'admin');

        $mapped->assertStatus(200);
        $mapped->assertSee('1 baris ditemukan');

        $byDevice = $this->getWithSession('devices/users?device_id=2', 'admin');

        $byDevice->assertStatus(200);
        $byDevice->assertSee('8888');
        $byDevice->assertSee('1 baris ditemukan');

        $search = $this->getWithSession('devices/users?q=8888', 'admin');

        $search->assertStatus(200);
        $search->assertSee('8888');
        $search->assertSee('1 baris ditemukan');
    }

    /**
     * Memastikan pemetaan berlaku lintas mesin dan mengisi log lama.
     */
    public function testLinkMapsAllDevicesAndBackfillsOldLogs(): void
    {
        $this->insertDeviceUser(1, 1, '9999', 'Budi Mesin', null);
        $this->insertDeviceUser(2, 2, '9999', 'Budi Mesin', null);
        $this->insertRawLog('9999', '2026-11-04 07:00:00', null);
        $this->insertRawLog('9999', '2026-11-05 08:00:00', null);
        $this->insertRawLog('9999', '2026-11-01 07:00:00', 6);

        $result = $this->postWithCsrf('devices/users/1/link', [
            'employee_id' => '5',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/users');
        $result->assertSessionHas('success');

        $users = $this->db->table('device_users')
            ->select('employee_id')
            ->where('pin', '9999')
            ->get()
            ->getResultArray();

        self::assertSame([5, 5], array_map(
            static fn (array $row): int => (int) $row['employee_id'],
            $users,
        ));

        $logs = $this->db->table('raw_logs')
            ->select('punch_time, employee_id')
            ->where('pin', '9999')
            ->orderBy('punch_time', 'ASC')
            ->get()
            ->getResultArray();

        self::assertSame([6, 5, 5], array_map(
            static fn (array $row): int => (int) $row['employee_id'],
            $logs,
        ));

        $queue = $this->db->table('calculation_queue')
            ->select('work_date, reason')
            ->where('employee_id', 5)
            ->orderBy('work_date', 'ASC')
            ->get()
            ->getResultArray();

        self::assertSame(
            ['2026-11-03', '2026-11-04', '2026-11-05'],
            array_map(static fn (array $row): string => (string) $row['work_date'], $queue),
        );
        self::assertSame(
            [CalculationService::REASON_PIN_MAPPING],
            array_values(array_unique(array_map(
                static fn (array $row): string => (string) $row['reason'],
                $queue,
            ))),
        );
    }

    /**
     * Memastikan pemetaan ulang ke pegawai yang sama hanya memberi informasi.
     */
    public function testLinkAlreadyLinkedReturnsInfo(): void
    {
        $this->insertDeviceUser(1, 1, '1001', 'Budi', 5);

        $result = $this->postWithCsrf('devices/users/1/link', [
            'employee_id' => '5',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/users');
        $result->assertSessionHas('info');
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan PIN yang sudah terhubung tidak dipetakan ulang ke pegawai lain.
     */
    public function testLinkDoesNotRemapAlreadyLinkedUser(): void
    {
        $this->insertDeviceUser(1, 1, '1001', 'Budi', 5);

        $result = $this->postWithCsrf('devices/users/1/link', [
            'employee_id' => '6',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/users');
        $result->assertSessionHas('info');

        $user = $this->db->table('device_users')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($user);
        self::assertSame(5, (int) $user['employee_id']);
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan PIN tanpa log lama tetap menghubungkan baris pengguna mesin.
     */
    public function testLinkWithoutOldLogsStillLinksDeviceUser(): void
    {
        $this->insertDeviceUser(1, 1, '9999', 'Budi Mesin', null);

        $result = $this->postWithCsrf('devices/users/1/link', [
            'employee_id' => '5',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/users');
        $result->assertSessionHas('success');

        $user = $this->db->table('device_users')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($user);
        self::assertSame(5, (int) $user['employee_id']);
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan pegawai yang tidak ada ditolak tanpa mengubah data.
     */
    public function testLinkRejectsUnknownEmployee(): void
    {
        $this->insertDeviceUser(1, 1, '9999', 'Budi Mesin', null);

        $result = $this->postWithCsrf('devices/users/1/link', [
            'employee_id' => '999',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/users');
        $result->assertSessionHas('error');

        $user = $this->db->table('device_users')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($user);
        self::assertNull($user['employee_id']);
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan baris pengguna mesin yang tidak ada menghasilkan 404.
     */
    public function testLinkMissingUserReturnsNotFound(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->postWithCsrf('devices/users/999/link', [
            'employee_id' => '5',
        ], $this->authSession('admin'));
    }

    /**
     * Memastikan form pembuatan pegawai menampilkan data mesin sebagai acuan.
     */
    public function testCreateEmployeeFormShowsMachineData(): void
    {
        $this->insertDeviceUser(1, 1, '7777', 'Budi Mesin', null);

        $result = $this->getWithSession('devices/users/1/create-employee', 'admin');

        $result->assertStatus(200);
        $result->assertSee('7777');
        $result->assertSee('Budi Mesin');
        $result->assertSee('Mesin Utama');
        $result->assertSee('Simpan dan hubungkan');
    }

    /**
     * Memastikan pembuatan pegawai memakai PIN mesin lalu mengisi log lama.
     */
    public function testCreateEmployeeMapsPinAndBackfillsLogs(): void
    {
        $this->insertDeviceUser(1, 1, '7777', 'Budi Mesin', null);
        $this->insertDeviceUser(2, 2, '7777', 'Budi Mesin', null);
        $this->insertRawLog('7777', '2026-11-06 07:00:00', null);

        $result = $this->postWithCsrf('devices/users/1/create-employee', [
            'employee_no'   => 'E100',
            'name'          => 'Budi Santoso',
            'department_id' => '1',
            'position'      => 'Staff',
            'join_date'     => '2026-01-01',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/users');
        $result->assertSessionHas('success');

        $employee = $this->db->table('employees')->where('pin', '7777')->get()->getRowArray();
        self::assertIsArray($employee);
        self::assertSame('E100', (string) $employee['employee_no']);
        self::assertSame('Budi Santoso', (string) $employee['name']);
        self::assertSame('active', (string) $employee['status']);
        self::assertSame(1, (int) $employee['department_id']);

        $employeeId = (int) $employee['id'];
        $users      = $this->db->table('device_users')
            ->select('employee_id')
            ->where('pin', '7777')
            ->get()
            ->getResultArray();

        self::assertSame([$employeeId, $employeeId], array_map(
            static fn (array $row): int => (int) $row['employee_id'],
            $users,
        ));

        $log = $this->db->table('raw_logs')->where('pin', '7777')->get()->getRowArray();
        self::assertIsArray($log);
        self::assertSame($employeeId, (int) $log['employee_id']);

        $queue = $this->db->table('calculation_queue')
            ->select('work_date')
            ->where('employee_id', $employeeId)
            ->orderBy('work_date', 'ASC')
            ->get()
            ->getResultArray();

        self::assertSame(
            ['2026-11-05', '2026-11-06'],
            array_map(static fn (array $row): string => (string) $row['work_date'], $queue),
        );
    }

    /**
     * Memastikan nomor pegawai ganda ditolak dan form dipertahankan.
     */
    public function testCreateEmployeeRejectsDuplicateEmployeeNo(): void
    {
        $this->insertDeviceUser(1, 1, '7777', 'Budi Mesin', null);

        $result = $this->postWithCsrf('devices/users/1/create-employee', [
            'employee_no'   => 'E005',
            'name'          => 'Budi Santoso',
            'department_id' => '1',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/users/1/create-employee');
        $result->assertSessionHas('error');
        self::assertSame(2, $this->db->table('employees')->countAllResults());

        $user = $this->db->table('device_users')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($user);
        self::assertNull($user['employee_id']);
    }

    /**
     * Memastikan baris yang sudah terhubung tidak dibuatkan pegawai baru.
     */
    public function testCreateEmployeeRejectsAlreadyLinkedUser(): void
    {
        $this->insertDeviceUser(1, 1, '1001', 'Budi', 5);

        $result = $this->postWithCsrf('devices/users/1/create-employee', [
            'employee_no'   => 'E100',
            'name'          => 'Budi Santoso',
            'department_id' => '1',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/users');
        $result->assertSessionHas('info');
        self::assertSame(2, $this->db->table('employees')->countAllResults());
    }

    /**
     * Memastikan validasi server menolak isian wajib yang kosong.
     */
    public function testCreateEmployeeValidatesRequiredFields(): void
    {
        $this->insertDeviceUser(1, 1, '7777', 'Budi Mesin', null);

        $result = $this->postWithCsrf('devices/users/1/create-employee', [
            'employee_no'   => '',
            'name'          => '',
            'department_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/users/1/create-employee');
        $result->assertSessionHas('errors');
        self::assertSame(2, $this->db->table('employees')->countAllResults());
    }

    /**
     * Memastikan baris pengguna mesin yang tidak ada menghasilkan 404.
     */
    public function testCreateEmployeeMissingUserReturnsNotFound(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->postWithCsrf('devices/users/999/create-employee', [
            'employee_no'   => 'E100',
            'name'          => 'Budi Santoso',
            'department_id' => '1',
        ], $this->authSession('admin'));
    }

    /**
     * Memastikan aksi per baris hanya mengantrikan perintah pada device aktif.
     */
    public function testPushNameQueuesCommandForActiveDeviceOnly(): void
    {
        $this->insertDeviceUser(1, 1, '1001', 'Budi', 5);
        $this->insertDeviceUser(2, 2, '1001', 'Budi', 5);
        $this->db->table('devices')->where('id', 2)->update(['status' => 'disabled']);

        $result = $this->postWithCsrf('devices/users/1/push-name', [], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/users');
        $result->assertSessionHas('success');

        $commands = $this->db->table('device_commands')->get()->getResultArray();
        self::assertCount(1, $commands);
        self::assertSame(1, (int) $commands[0]['device_id']);
        self::assertStringContainsString('PIN=1001', (string) $commands[0]['command_text']);
        self::assertStringContainsString('Name=Pegawai Lima', (string) $commands[0]['command_text']);

        $statuses = array_map(
            static fn (array $row): string => (string) $row['push_status'],
            $this->db->table('device_users')->orderBy('id', 'ASC')->get()->getResultArray(),
        );
        self::assertSame(['queued', 'none'], $statuses);
    }

    /**
     * Memastikan kirim semua hanya mencakup pegawai terhubung pada device aktif.
     */
    public function testPushAllQueuesCommandsForMappedActiveUsers(): void
    {
        $this->db->table('devices')->insert([
            'id'            => 3,
            'serial_number' => 'DEV003',
            'name'          => 'Mesin Nonaktif',
            'timezone'      => 'Asia/Jakarta',
            'status'        => 'disabled',
            'created_at'    => self::NOW,
        ]);
        $this->insertDeviceUser(1, 1, '1001', 'Budi', 5);
        $this->insertDeviceUser(2, 2, '1001', 'Budi', 5);
        $this->insertDeviceUser(3, 3, '1001', 'Budi', 5);
        $this->insertDeviceUser(4, 1, '8888', 'Sari', null);

        $result = $this->postWithCsrf('devices/users/push-all', [], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/users');
        $result->assertSessionHas('success');

        $commands = $this->db->table('device_commands')
            ->select('device_id')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
        self::assertSame([1, 2], array_map(
            static fn (array $row): int => (int) $row['device_id'],
            $commands,
        ));

        $statuses = array_map(
            static fn (array $row): string => (string) $row['push_status'],
            $this->db->table('device_users')->orderBy('id', 'ASC')->get()->getResultArray(),
        );
        self::assertSame(['queued', 'queued', 'none', 'none'], $statuses);
    }

    /**
     * Menyisipkan satu baris pengguna mesin.
     *
     * @param int      $id         ID baris
     * @param int      $deviceId   ID device
     * @param string   $pin        PIN mesin
     * @param string   $name       nama dari mesin
     * @param int|null $employeeId ID pegawai hasil pemetaan, atau null
     */
    private function insertDeviceUser(
        int $id,
        int $deviceId,
        string $pin,
        string $name,
        ?int $employeeId,
    ): void {
        $this->db->table('device_users')->insert([
            'id'            => $id,
            'device_id'     => $deviceId,
            'pin'           => $pin,
            'name'          => $name,
            'privilege'     => 0,
            'employee_id'   => $employeeId,
            'push_status'   => 'none',
            'first_seen_at' => self::NOW,
            'last_seen_at'  => self::NOW,
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Menyisipkan satu baris log tap mentah.
     *
     * @param string   $pin        PIN mesin
     * @param string   $punchTime  waktu tap
     * @param int|null $employeeId ID pegawai hasil pemetaan, atau null
     */
    private function insertRawLog(string $pin, string $punchTime, ?int $employeeId): void
    {
        $this->db->table('raw_logs')->insert([
            'device_id'   => 1,
            'pin'         => $pin,
            'punch_time'  => $punchTime,
            'raw_line'    => $pin . "\t" . $punchTime . "\t0\t1\t0",
            'employee_id' => $employeeId,
            'received_at' => self::NOW,
        ]);
    }

    /**
     * Menyusun baris pegawai uji.
     *
     * @param int    $id   ID pegawai
     * @param string $no   nomor pegawai
     * @param string $pin  PIN mesin
     * @param string $name nama pegawai
     *
     * @return array<string, mixed> baris siap disisipkan
     */
    private function employeeRow(int $id, string $no, string $pin, string $name): array
    {
        return [
            'id'            => $id,
            'employee_no'   => $no,
            'pin'           => $pin,
            'name'          => $name,
            'department_id' => 1,
            'status'        => 'active',
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Menyusun baris device uji.
     *
     * @param int    $id     ID device
     * @param string $serial serial number
     * @param string $name   nama mesin
     *
     * @return array<string, mixed> baris siap disisipkan
     */
    private function deviceRow(int $id, string $serial, string $name): array
    {
        return [
            'id'            => $id,
            'serial_number' => $serial,
            'name'          => $name,
            'timezone'      => 'Asia/Jakarta',
            'status'        => 'active',
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Mengirim GET dengan sesi pengguna tertentu.
     *
     * @param string $path path tujuan
     * @param string $role role pengguna uji
     *
     * @return TestResponse respons hasil request
     */
    private function getWithSession(string $path, string $role): TestResponse
    {
        return $this->withSession($this->authSession($role))->get($path);
    }

    /**
     * Mengirim POST beserta token CSRF yang sah.
     *
     * @param string               $path    tujuan request
     * @param array<string, mixed> $data    data form tanpa token CSRF
     * @param array<string, mixed> $session nilai sesi awal
     *
     * @return TestResponse respons hasil request
     */
    private function postWithCsrf(string $path, array $data, array $session): TestResponse
    {
        $token = csrf_hash();

        $data['csrf_test_name']    = $token;
        $session['csrf_test_name'] = $token;

        return $this->withSession($session)->post($path, $data);
    }

    /**
     * Membuat isi sesi pengguna yang sudah login.
     *
     * @param string $role role pengguna uji
     *
     * @return array<string, mixed> data sesi pengguna
     */
    private function authSession(string $role): array
    {
        return [
            AuthService::SESSION_KEY => [
                'id'                   => 1,
                'username'             => 'user',
                'name'                 => 'User Uji',
                'role'                 => $role,
                'department_id'        => null,
                'must_change_password' => false,
            ],
        ];
    }
}
