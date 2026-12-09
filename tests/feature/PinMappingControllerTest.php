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
 * Menguji halaman dan aksi pemetaan PIN mesin yang belum terdaftar (T-008).
 *
 * @internal
 */
final class PinMappingControllerTest extends CIUnitTestCase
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
     * Menyiapkan organisasi, pegawai, device, dan cache untuk seluruh tes.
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

        $this->db->table('employees')->insertBatch([
            [
                'id'            => 5,
                'employee_no'   => 'E005',
                'pin'           => '1001',
                'name'          => 'Pegawai Lima',
                'department_id' => 1,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 6,
                'employee_no'   => 'E006',
                'pin'           => '2002',
                'name'          => 'Pegawai Enam',
                'department_id' => 1,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
        ]);

        $this->db->table('devices')->insert([
            'id'            => 1,
            'serial_number' => 'DEV001',
            'name'          => 'Mesin Utama',
            'timezone'      => 'Asia/Jakarta',
            'status'        => 'active',
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Memastikan tamu diarahkan ke halaman login.
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('devices/unmapped-pins')->assertRedirectTo('/login');
    }

    /**
     * Memastikan role selain admin tidak boleh membuka halaman pemetaan PIN.
     */
    public function testNonAdminIsForbidden(): void
    {
        $this->getWithSession('devices/unmapped-pins', 'hr')->assertStatus(403);
        $this->getWithSession('devices/unmapped-pins', 'supervisor')->assertStatus(403);
    }

    /**
     * Memastikan daftar mengelompokkan PIN dan menyembunyikan log terpetakan.
     */
    public function testAdminSeesUnmappedPinsGroupedByPin(): void
    {
        $this->insertRawLog('9999', '2026-11-04 07:00:00', null);
        $this->insertRawLog('9999', '2026-11-05 08:00:00', null);
        $this->insertRawLog('8888', '2026-11-04 09:00:00', null);
        $this->insertRawLog('MAPPED01', '2026-11-04 10:00:00', 5);

        $result = $this->getWithSession('devices/unmapped-pins', 'admin');

        $result->assertStatus(200);
        $result->assertSee('PIN belum terhubung');
        $result->assertSee('9999');
        $result->assertSee('8888');
        $result->assertDontSee('MAPPED01');
        $result->assertSee('2 PIN ditemukan');

        $filtered = $this->getWithSession('devices/unmapped-pins?q=9999', 'admin');

        $filtered->assertStatus(200);
        $filtered->assertSee('9999');
        $filtered->assertDontSee('8888');
    }

    /**
     * Memastikan pemetaan massal mengisi log lama dan enqueue tanggal + H-1.
     */
    public function testMappingUpdatesAllOldLogsAndEnqueuesAffectedDates(): void
    {
        $this->insertRawLog('9999', '2026-11-04 07:00:00', null);
        $this->insertRawLog('9999', '2026-11-04 17:00:00', null);
        $this->insertRawLog('9999', '2026-11-05 08:00:00', null);
        $this->insertRawLog('9999', '2026-11-01 07:00:00', 6);

        $result = $this->postWithCsrf('devices/unmapped-pins/map', [
            'pin'         => '9999',
            'employee_id' => '5',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/unmapped-pins');
        $result->assertSessionHas('success');

        $logs = $this->db->table('raw_logs')
            ->select('punch_time, employee_id')
            ->where('pin', '9999')
            ->orderBy('punch_time', 'ASC')
            ->get()
            ->getResultArray();

        self::assertSame([6, 5, 5, 5], array_map(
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
     * Memastikan log yang sudah terpetakan tidak ditimpa oleh aksi baru.
     */
    public function testMappingDoesNotOverwriteAlreadyMappedLogs(): void
    {
        $this->insertRawLog('9999', '2026-11-04 07:00:00', null);
        $this->insertRawLog('9999', '2026-11-04 17:00:00', 6);

        $this->postWithCsrf('devices/unmapped-pins/map', [
            'pin'         => '9999',
            'employee_id' => '5',
        ], $this->authSession('admin'))->assertRedirectTo('/devices/unmapped-pins');

        $rows = $this->db->table('raw_logs')
            ->select('punch_time, employee_id')
            ->where('pin', '9999')
            ->orderBy('punch_time', 'ASC')
            ->get()
            ->getResultArray();

        self::assertSame(5, (int) $rows[0]['employee_id']);
        self::assertSame(6, (int) $rows[1]['employee_id']);
    }

    /**
     * Memastikan pegawai yang tidak ada ditolak tanpa mengubah data.
     */
    public function testMappingRejectsUnknownEmployee(): void
    {
        $this->insertRawLog('9999', '2026-11-04 07:00:00', null);

        $result = $this->postWithCsrf('devices/unmapped-pins/map', [
            'pin'         => '9999',
            'employee_id' => '999',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/unmapped-pins');
        $result->assertSessionHas('error');

        $log = $this->db->table('raw_logs')->where('pin', '9999')->get()->getRowArray();
        self::assertIsArray($log);
        self::assertNull($log['employee_id']);
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan PIN yang tidak punya log menghasilkan pesan kesalahan.
     */
    public function testMappingUnknownPinReturnsError(): void
    {
        $result = $this->postWithCsrf('devices/unmapped-pins/map', [
            'pin'         => '7777',
            'employee_id' => '5',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/unmapped-pins');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan input tanpa pegawai ditolak oleh validasi server.
     */
    public function testMappingRequiresEmployeeSelection(): void
    {
        $this->insertRawLog('9999', '2026-11-04 07:00:00', null);

        $result = $this->postWithCsrf('devices/unmapped-pins/map', [
            'pin'         => '9999',
            'employee_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/devices/unmapped-pins');
        $result->assertSessionHas('errors');

        $log = $this->db->table('raw_logs')->where('pin', '9999')->get()->getRowArray();
        self::assertIsArray($log);
        self::assertNull($log['employee_id']);
    }

    /**
     * Menyisipkan satu baris log tap mesin pada device uji.
     *
     * @param string      $pin         PIN mesin
     * @param string      $punchTime   waktu tap
     * @param int|null    $employeeId  ID pegawai hasil pemetaan, atau null
     * @param string|null $processedAt waktu proses, atau null bila belum diproses
     */
    private function insertRawLog(
        string $pin,
        string $punchTime,
        ?int $employeeId,
        ?string $processedAt = null,
    ): void {
        $this->db->table('raw_logs')->insert([
            'device_id'    => 1,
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
