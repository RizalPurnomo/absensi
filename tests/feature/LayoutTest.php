<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Memverifikasi layout utama dan menu berbasis role (acceptance T-004).
 *
 * Dashboard kini membaca data nyata (T-029), sehingga tes memakai database uji
 * yang dimigrasi agar halaman dapat dirender.
 *
 * @internal
 */
final class LayoutTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /**
     * Membersihkan sesi setelah setiap pengujian.
     */
    protected function tearDown(): void
    {
        $_SESSION = [];

        parent::tearDown();
    }

    /**
     * Memastikan administrator melihat menu khusus admin pada dashboard.
     */
    public function testAdminMenuIsVisible(): void
    {
        $result = $this->withSession($this->authSession('admin'))->get('/');

        $result->assertStatus(200);
        $result->assertSee('Dashboard');
        $result->assertSee('Device');
        $result->assertSee('Pegawai Mesin');
        $result->assertSee('Pengaturan');
        $result->assertSee('Pengguna');
    }

    /**
     * Memastikan HR tidak melihat menu khusus administrator.
     */
    public function testHrMenuHidesAdminOnlyItems(): void
    {
        $result = $this->withSession($this->authSession('hr'))->get('/');

        $result->assertStatus(200);
        $result->assertSee('Departemen');
        $result->assertSee('Calculate');
        $result->assertDontSee('/devices"');
        $result->assertDontSee('/devices/users');
        $result->assertDontSee('Pegawai Mesin');
        $result->assertDontSee('Pengaturan');
        $result->assertDontSee('Pengguna');
    }

    /**
     * Memastikan supervisor melihat menu operasional dan laporan yang diizinkan.
     */
    public function testSupervisorMenuIsLimitedToDepartmentScope(): void
    {
        $result = $this->withSession($this->authSession('supervisor'))->get('/');

        $result->assertStatus(200);
        $result->assertSee('Exception');
        $result->assertSee('Schedule');
        $result->assertSee('Attendance Report');
        $result->assertSee('Summary Report');
        $result->assertDontSee('Departemen');
        $result->assertDontSee('Raw Data');
        $result->assertDontSee('Calculate');
    }

    /**
     * Memastikan halaman login memakai layout yang sama tanpa sidebar.
     */
    public function testGuestLoginUsesSameLayoutWithoutMenu(): void
    {
        $result = $this->get('login');

        $result->assertStatus(200);
        $result->assertSee('Absensi PKC Matraman');
        $result->assertSee('Masuk ke akun Anda');
        $result->assertDontSee('Attendance Report');
        $result->assertDontSee('Keluar');
    }

    /**
     * Memastikan flash message dari session tampil di layout.
     */
    public function testFlashMessageIsRendered(): void
    {
        $result = $this->withSession([
            ...$this->authSession('hr'),
            'success'   => 'Data berhasil disimpan.',
            '__ci_vars' => ['success' => 'new'],
        ])->get('/');

        $result->assertStatus(200);
        $result->assertSee('Data berhasil disimpan.');
    }

    /**
     * Memastikan pengguna yang wajib ganti password memakai layout yang sama
     * tetapi belum melihat menu.
     */
    public function testForcedPasswordChangeHidesMenu(): void
    {
        $result = $this->withSession($this->authSession('admin', true))->get('change-password');

        $result->assertStatus(200);
        $result->assertSee('Absensi PKC Matraman');
        $result->assertSee('Ganti Password');
        $result->assertDontSee('Attendance Report');
        $result->assertDontSee('Pengaturan');
    }

    /**
     * Memastikan halaman 404 juga memakai layout utama.
     */
    public function testNotFoundPageUsesSameLayout(): void
    {
        $html = view('errors/html/error_404');

        self::assertStringContainsString('Halaman tidak ditemukan', $html);
        self::assertStringContainsString('Absensi PKC Matraman', $html);
    }

    /**
     * Membuat isi sesi pengguna yang sudah login.
     *
     * @param string $role               role pengguna uji
     * @param bool   $mustChangePassword penanda wajib ganti password
     *
     * @return array<string, mixed> data sesi pengguna
     */
    private function authSession(string $role, bool $mustChangePassword = false): array
    {
        return [
            AuthService::SESSION_KEY => [
                'id'                   => 1,
                'username'             => 'user',
                'name'                 => 'User Uji',
                'role'                 => $role,
                'department_id'        => null,
                'must_change_password' => $mustChangePassword,
            ],
        ];
    }
}
