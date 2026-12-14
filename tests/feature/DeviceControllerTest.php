<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use App\Services\CalculationService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use CodeIgniter\Test\TestResponse;
use Config\Services;

/**
 * Menguji halaman manajemen device dan antrian perintah (acceptance T-007 dan
 * T-032).
 *
 * @internal
 */
final class DeviceControllerTest extends CIUnitTestCase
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
     * Menyiapkan data organisasi dan cache yang dipakai seluruh tes.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Services::injectMock('cache', new MockCache());

        $this->db->table('departments')->insert([
            'id'         => 1,
            'parent_id'  => null,
            'code'       => 'OPS',
            'name'       => 'Operasional',
            'created_at' => self::NOW,
        ]);

        $this->db->table('employees')->insert([
            'id'            => 5,
            'employee_no'   => 'E005',
            'pin'           => '1001',
            'name'          => 'Pegawai Lima',
            'department_id' => 1,
            'status'        => 'active',
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Memastikan tamu diarahkan ke halaman login.
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('devices')->assertRedirectTo('/login');
    }

    /**
     * Memastikan role selain admin tidak boleh membuka halaman device.
     */
    public function testNonAdminIsForbidden(): void
    {
        $this->getWithSession('devices', 'hr')->assertStatus(403);
        $this->getWithSession('devices', 'supervisor')->assertStatus(403);
    }

    /**
     * Memastikan daftar device menampilkan data dan filter status bekerja.
     */
    public function testAdminSeesDeviceListWithStatusFilter(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');
        $this->insertDevice(2, 'DEV002', 'pending');

        $result = $this->getWithSession('devices', 'admin');

        $result->assertStatus(200);
        $result->assertSee('DEV001');
        $result->assertSee('DEV002');
        $result->assertSee('Daftar mesin');

        $filtered = $this->getWithSession('devices?status=pending', 'admin');

        $filtered->assertStatus(200);
        $filtered->assertSee('DEV002');
        $filtered->assertDontSee('DEV001');
    }

    /**
     * Memastikan detail device menampilkan request ADMS terakhir.
     */
    public function testDetailShowsMachineInfoAndRecentRequests(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');

        $this->db->table('adms_request_logs')->insert([
            'serial_number' => 'DEV001',
            'method'        => 'GET',
            'path'          => '/iclock/getrequest',
            'query_string'  => 'SN=DEV001',
            'body'          => null,
            'created_at'    => self::NOW,
        ]);

        $result = $this->getWithSession('devices/1', 'admin');

        $result->assertStatus(200);
        $result->assertSee('DEV001');
        $result->assertSee('/iclock/getrequest');
        $result->assertSee('Request ADMS terakhir');
        $result->assertSee('Tarik daftar pegawai');
    }

    /**
     * Memastikan aktivasi device pending meng-enqueue log yang belum diproses.
     */
    public function testActivationEnqueuesUnprocessedRawLogs(): void
    {
        $this->insertDevice(1, 'DEV001', 'pending');
        $this->insertRawLog(1, '1001', '2026-11-04 07:52:10', 5, null);
        $this->insertRawLog(1, '1001', '2026-11-03 08:01:00', 5, '2026-11-04 00:00:00');
        $this->insertRawLog(1, '9999', '2026-11-05 09:00:00', null, null);

        $result = $this->postWithCsrf('devices/1/activate', [], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/1');

        $device = $this->db->table('devices')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($device);
        self::assertSame('active', $device['status']);

        $dates = array_map(
            static fn (array $row): string => (string) $row['work_date'],
            $this->db->table('calculation_queue')
                ->select('work_date')
                ->where('employee_id', 5)
                ->orderBy('work_date', 'ASC')
                ->get()
                ->getResultArray(),
        );

        self::assertSame(['2026-11-03', '2026-11-04'], $dates);

        $reasons = $this->db->table('calculation_queue')
            ->select('reason')
            ->distinct()
            ->get()
            ->getResultArray();
        self::assertSame(
            [CalculationService::REASON_DEVICE_ACTIVATION],
            array_map(static fn (array $row): string => (string) $row['reason'], $reasons),
        );

        $command = $this->db->table('device_commands')->where('device_id', 1)->get()->getRowArray();
        self::assertIsArray($command);
        self::assertSame('DATA QUERY USERINFO', $command['command_text']);
        self::assertSame('pending', $command['status']);
    }

    /**
     * Memastikan tombol tarik daftar pegawai mengantrikan perintah USERINFO.
     */
    public function testPullUsersQueuesDataQueryUserInfoCommand(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');

        $this->postWithCsrf('devices/1/pull-users', [], $this->authSession('admin'))
            ->assertRedirectTo('/devices/1');

        $command = $this->db->table('device_commands')->where('device_id', 1)->get()->getRowArray();
        self::assertIsArray($command);
        self::assertSame('DATA QUERY USERINFO', $command['command_text']);
        self::assertSame('pending', $command['status']);

        $result = $this->get('iclock/getrequest?SN=DEV001');

        self::assertSame(
            'C:' . $command['id'] . ':DATA QUERY USERINFO',
            (string) $result->response()->getBody(),
        );
    }

    /**
     * Memastikan klik berulang tidak menumpuk perintah tarik daftar pegawai.
     */
    public function testPullUsersDoesNotQueueDuplicateCommand(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');

        $this->postWithCsrf('devices/1/pull-users', [], $this->authSession('admin'));
        $second = $this->postWithCsrf('devices/1/pull-users', [], $this->authSession('admin'));

        $second->assertRedirectTo('/devices/1');
        $second->assertSessionHas('info');
        self::assertSame(1, $this->db->table('device_commands')->countAllResults());
    }

    /**
     * Memastikan tarik daftar pegawai ditolak untuk device yang belum aktif.
     */
    public function testPullUsersRejectedForInactiveDevice(): void
    {
        $this->insertDevice(1, 'DEV001', 'pending');

        $result = $this->postWithCsrf('devices/1/pull-users', [], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/1');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('device_commands')->countAllResults());
    }

    /**
     * Memastikan device aktif dapat dinonaktifkan tanpa menghapus datanya.
     */
    public function testDeactivateChangesStatusToDisabled(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');

        $this->postWithCsrf('devices/1/deactivate', [], $this->authSession('admin'))
            ->assertRedirectTo('/devices/1');

        $device = $this->db->table('devices')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($device);
        self::assertSame('disabled', $device['status']);
    }

    /**
     * Memastikan perintah reboot muncul pada polling `getrequest` berikutnya.
     */
    public function testRebootCommandAppearsOnNextGetRequest(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');

        $this->postWithCsrf('devices/1/reboot', [], $this->authSession('admin'))
            ->assertRedirectTo('/devices/1');

        $command = $this->db->table('device_commands')->where('device_id', 1)->get()->getRowArray();
        self::assertIsArray($command);
        self::assertSame('REBOOT', $command['command_text']);
        self::assertSame('pending', $command['status']);

        $result = $this->get('iclock/getrequest?SN=DEV001');

        $result->assertStatus(200);
        self::assertSame(
            'C:' . $command['id'] . ':REBOOT',
            (string) $result->response()->getBody(),
        );

        $sent = $this->db->table('device_commands')->where('id', $command['id'])->get()->getRowArray();
        self::assertSame('sent', $sent['status']);
    }

    /**
     * Memastikan perintah tarik ulang log memakai rentang tanggal yang diminta.
     */
    public function testPullLogsQueuesDataQueryCommand(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');

        $this->postWithCsrf('devices/1/pull-logs', [
            'start_date' => '2026-11-01',
            'end_date'   => '2026-11-02',
        ], $this->authSession('admin'))->assertRedirectTo('/devices/1');

        $command = $this->db->table('device_commands')->where('device_id', 1)->get()->getRowArray();
        self::assertIsArray($command);
        self::assertSame(
            'DATA QUERY ATTLOG StartTime=2026-11-01 00:00:00 EndTime=2026-11-02 23:59:59',
            $command['command_text'],
        );
        self::assertSame('pending', $command['status']);
    }

    /**
     * Memastikan rentang tanggal terbalik ditolak sebelum perintah dibuat.
     */
    public function testPullLogsRejectsReversedDateRange(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');

        $result = $this->postWithCsrf('devices/1/pull-logs', [
            'start_date' => '2026-11-05',
            'end_date'   => '2026-11-01',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/1');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('device_commands')->countAllResults());
    }

    /**
     * Memastikan perintah tidak diantrikan untuk device yang belum aktif.
     */
    public function testCommandIsRejectedForInactiveDevice(): void
    {
        $this->insertDevice(1, 'DEV001', 'pending');

        $result = $this->postWithCsrf('devices/1/reboot', [], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/1');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('device_commands')->countAllResults());
    }

    /**
     * Menyisipkan satu device uji.
     *
     * @param int    $id     ID device
     * @param string $serial serial number
     * @param string $status status device
     */
    private function insertDevice(int $id, string $serial, string $status): void
    {
        $this->db->table('devices')->insert([
            'id'            => $id,
            'serial_number' => $serial,
            'name'          => 'Mesin ' . $serial,
            'timezone'      => 'Asia/Jakarta',
            'status'        => $status,
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Menyisipkan satu baris log tap mesin.
     *
     * @param int         $deviceId    ID device
     * @param string      $pin         PIN mesin
     * @param string      $punchTime   waktu tap
     * @param int|null    $employeeId  ID pegawai hasil pemetaan, atau null
     * @param string|null $processedAt waktu proses, atau null bila belum diproses
     */
    private function insertRawLog(
        int $deviceId,
        string $pin,
        string $punchTime,
        ?int $employeeId,
        ?string $processedAt,
    ): void {
        $this->db->table('raw_logs')->insert([
            'device_id'    => $deviceId,
            'pin'          => $pin,
            'punch_time'   => $punchTime,
            'raw_line'     => $pin . "\t" . $punchTime . "\t0\t1\t0",
            'employee_id'  => $employeeId,
            'received_at'  => self::NOW,
            'processed_at' => $processedAt,
        ]);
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
