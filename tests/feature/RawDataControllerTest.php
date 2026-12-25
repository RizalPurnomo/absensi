<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * Menguji halaman laporan Raw Data lewat pipeline HTTP (T-023).
 *
 * @internal
 */
final class RawDataControllerTest extends CIUnitTestCase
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
    private const NOW = '2026-12-11 12:00:00';

    /** Tanggal laporan utama. */
    private const DATE = '2026-12-11';

    /**
     * Menyiapkan departemen, pegawai, mesin, dan tap mentah.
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
            $this->employeeRow(1, 'E001', '1001', 'Pegawai Satu'),
            $this->employeeRow(2, 'E002', '2002', 'Pegawai Dua'),
        ]);

        $this->db->table('devices')->insertBatch([
            $this->deviceRow(1, 'DEV001', 'Mesin Utama', 'active'),
            $this->deviceRow(2, 'DEV002', 'Mesin Lama', 'disabled'),
        ]);

        $this->db->table('device_users')->insert([
            'device_id'     => 1,
            'pin'           => '8888',
            'name'          => 'Nama Dari Mesin',
            'privilege'     => 0,
            'employee_id'   => null,
            'push_status'   => 'none',
            'first_seen_at' => self::NOW,
            'last_seen_at'  => self::NOW,
            'created_at'    => self::NOW,
        ]);

        $this->db->table('raw_logs')->insertBatch([
            $this->rawRow(1, '1001', '2026-12-10 08:00:00', 1),
            $this->rawRow(1, '1001', '2026-12-11 08:00:00', 1),
            $this->rawRow(2, '2002', '2026-12-11 09:00:00', 2),
            $this->rawRow(1, '9999', '2026-12-11 10:00:00', null),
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
     * Laporan hanya dapat diakses admin dan HR.
     */
    public function testAccessIsRestrictedToAdminAndHr(): void
    {
        $this->get('reports/raw')->assertRedirectTo('/login');
        $this->getWithSession('reports/raw', 'supervisor')->assertStatus(403);
        $this->getWithSession('reports/raw', 'hr')->assertStatus(200);
        $this->getWithSession('reports/raw', 'admin')->assertStatus(200);
    }

    /**
     * Halaman menampilkan tap, nama terpetakan, dan PIN belum terdaftar.
     */
    public function testIndexRendersTapRowsAndUnmappedPin(): void
    {
        $result = $this->getWithSession('reports/raw?date=' . self::DATE, 'hr');

        $result->assertStatus(200);
        $result->assertSee('Tap pada 11-12-2026');
        $result->assertSee('3 baris ditemukan');
        $result->assertSee('Pegawai Satu');
        $result->assertSee('Pegawai Dua');
        $result->assertSee('Belum terdaftar');
        $result->assertSee('Mesin Utama');
        $result->assertSee('Nonaktif');
    }

    /**
     * Filter mesin dan PIN mempersempit hasil pada tanggal terpilih.
     */
    public function testIndexAppliesDeviceAndPinFilters(): void
    {
        $result = $this->getWithSession(
            'reports/raw?date=' . self::DATE . '&device=2&pin=2002',
            'admin',
        );

        $result->assertStatus(200);
        $result->assertSee('1 baris ditemukan');
        $result->assertSee('Pegawai Dua');
        $result->assertDontSee('Pegawai Satu');
        $result->assertDontSee('Belum terdaftar');
    }

    /**
     * Filter rentang periode dan multi-pegawai (dari tarikan mesin) mempersempit hasil.
     */
    public function testIndexAppliesPeriodRangeAndMultiplePinsFilter(): void
    {
        $result = $this->getWithSession(
            'reports/raw?period_start=2026-12-10&period_end=2026-12-11&pins[]=1001&pins[]=2002',
            'admin',
        );

        $result->assertStatus(200);
        $result->assertSee('Tap periode 10-12-2026 s.d. 11-12-2026');
        $result->assertSee('3 baris ditemukan');
        $result->assertSee('Pegawai Satu');
        $result->assertSee('Pegawai Dua');
        $result->assertSee('Nama Dari Mesin');
        self::assertStringNotContainsString('>9999<', (string) $result->response()->getBody());
    }

    /**
     * Tanggal tidak valid diganti hari ini dan pengguna diberi peringatan.
     */
    public function testInvalidDateFallsBackToTodayWithWarning(): void
    {
        $result = $this->getWithSession('reports/raw?date=2026-02-31', 'hr');

        $result->assertStatus(200);
        $result->assertSee('Rentang tanggal tidak valid');
    }

    /**
     * Paginasi membagi 26 baris menjadi dua halaman di sisi server.
     */
    public function testIndexPaginatesRowsOnTheServer(): void
    {
        $rows = [];

        for ($minute = 0; $minute < 26; $minute++) {
            $rows[] = $this->rawRow(
                1,
                sprintf('P%02d', $minute),
                sprintf('2026-12-05 00:%02d:00', $minute),
                1,
            );
        }

        $this->db->table('raw_logs')->insertBatch($rows);

        $first = $this->getWithSession('reports/raw?date=2026-12-05', 'hr');
        $first->assertSee('26 baris ditemukan');
        $first->assertSee('P25');
        $first->assertSee('Halaman');

        $second = $this->getWithSession('reports/raw?date=2026-12-05&page=2', 'hr');
        $second->assertSee('P00');
        $second->assertDontSee('P25');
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
     * Membuat isi sesi pengguna yang sudah login.
     *
     * @param string $role role pengguna uji
     *
     * @return array<string, mixed> data sesi pengguna
     */
    private function authSession(string $role): array
    {
        $id = match ($role) {
            'admin' => 1,
            'hr'    => 2,
            default => 3,
        };

        return [
            AuthService::SESSION_KEY => [
                'id'                   => $id,
                'username'             => $role,
                'name'                 => ucfirst($role) . ' Uji',
                'role'                 => $role,
                'department_id'        => null,
                'must_change_password' => false,
            ],
        ];
    }

    /**
     * Membuat baris pegawai uji.
     *
     * @param int    $id         ID pegawai
     * @param string $employeeNo nomor pegawai
     * @param string $pin        PIN mesin
     * @param string $name       nama pegawai
     *
     * @return array<string, mixed> baris siap insert
     */
    private function employeeRow(int $id, string $employeeNo, string $pin, string $name): array
    {
        return [
            'id'            => $id,
            'employee_no'   => $employeeNo,
            'pin'           => $pin,
            'name'          => $name,
            'department_id' => 1,
            'join_date'     => '2025-01-01',
            'resign_date'   => null,
            'status'        => 'active',
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Membuat baris mesin uji.
     *
     * @param int    $id           ID mesin
     * @param string $serialNumber serial number
     * @param string $name         nama mesin
     * @param string $status       status mesin
     *
     * @return array<string, mixed> baris siap insert
     */
    private function deviceRow(int $id, string $serialNumber, string $name, string $status): array
    {
        return [
            'id'            => $id,
            'serial_number' => $serialNumber,
            'name'          => $name,
            'timezone'      => 'Asia/Jakarta',
            'status'        => $status,
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Membuat satu baris tap mentah.
     *
     * @param int      $deviceId   ID mesin
     * @param string   $pin        PIN mesin
     * @param string   $punchTime  waktu tap `Y-m-d H:i:s`
     * @param int|null $employeeId ID pegawai hasil pemetaan, atau null
     *
     * @return array<string, mixed> baris siap insert
     */
    private function rawRow(int $deviceId, string $pin, string $punchTime, ?int $employeeId): array
    {
        return [
            'device_id'   => $deviceId,
            'pin'         => $pin,
            'punch_time'  => $punchTime,
            'verify_type' => 1,
            'raw_line'    => $pin . "\t" . $punchTime,
            'employee_id' => $employeeId,
            'received_at' => $punchTime,
        ];
    }
}
