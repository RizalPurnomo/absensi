<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;

/**
 * Menguji alur autentikasi web (login, logout, ganti password, throttle).
 *
 * @internal
 */
final class AuthControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    /**
     * Namespace migration aplikasi (bawaan CIUnitTestCase bukan `App`).
     *
     * @var string
     */
    protected $namespace = 'App';

    /**
     * Password yang dipakai pengguna uji.
     */
    private const TEST_PASSWORD = 'rahasia123';

    /**
     * Menyiapkan pengguna uji sebelum setiap pengujian.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Services::injectMock('cache', new \CodeIgniter\Test\Mock\MockCache());

        $hash = password_hash(self::TEST_PASSWORD, PASSWORD_DEFAULT);
        $now  = '2026-12-04 00:00:00';

        $this->db->table('users')->insertBatch([
            [
                'id'                   => 1,
                'username'             => 'admin',
                'password_hash'        => $hash,
                'must_change_password' => 1,
                'name'                 => 'Admin Uji',
                'role'                 => 'admin',
                'department_id'        => null,
                'is_active'            => 1,
                'last_login_at'        => null,
                'created_at'           => $now,
            ],
            [
                'id'                   => 2,
                'username'             => 'hr',
                'password_hash'        => $hash,
                'must_change_password' => 0,
                'name'                 => 'HR Uji',
                'role'                 => 'hr',
                'department_id'        => null,
                'is_active'            => 1,
                'last_login_at'        => null,
                'created_at'           => $now,
            ],
        ]);
    }

    /**
     * Memastikan login berhasil membuat sesi dan mengarahkan admin awal ke ganti password.
     */
    public function testLoginSuccessRedirectsToChangePasswordWhenRequired(): void
    {
        $result = $this->postWithCsrf('login', [
            'username' => 'admin',
            'password' => self::TEST_PASSWORD,
        ]);

        $result->assertRedirectTo('/change-password');
        $result->assertSessionHas(AuthService::SESSION_KEY);
    }

    /**
     * Memastikan kredensial salah ditolak dan tidak membuat sesi login.
     */
    public function testLoginFailureShowsError(): void
    {
        $result = $this->postWithCsrf('login', [
            'username' => 'admin',
            'password' => 'salah',
        ]);

        $result->assertRedirectTo('/login');
        $result->assertSessionMissing(AuthService::SESSION_KEY);
    }

    /**
     * Memastikan percobaan login dibatasi setelah 5 kegagalan.
     */
    public function testLoginIsThrottledAfterFiveFailures(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postWithCsrf('login', [
                'username' => 'admin',
                'password' => 'salah',
            ]);
        }

        $result = $this->postWithCsrf('login', [
            'username' => 'admin',
            'password' => 'salah',
        ]);

        $result->assertRedirectTo('/login');
        $result->assertSessionHas('error', 'Terlalu banyak percobaan gagal. Coba lagi dalam 15 menit.');
    }

    /**
     * Memastikan logout menghapus sesi dan mengarahkan ke halaman login.
     */
    public function testLogoutClearsSession(): void
    {
        $result = $this->postWithCsrf('logout', [], $this->authSession('hr', false));

        $result->assertRedirectTo('/login');
        $result->assertSessionMissing(AuthService::SESSION_KEY);
    }

    /**
     * Memastikan pengguna yang wajib ganti password dipaksa ke halaman ganti password.
     */
    public function testForcedPasswordChangeRedirectsProtectedPage(): void
    {
        $result = $this->withSession($this->authSession('admin', true))->get('/');

        $result->assertRedirectTo('/change-password');
    }

    /**
     * Memastikan ganti password berhasil memperbarui hash dan status wajib ganti password.
     */
    public function testChangePasswordUpdatesHashAndClearsFlag(): void
    {
        $result = $this->postWithCsrf('change-password', [
            'current_password' => self::TEST_PASSWORD,
            'new_password'     => 'password-baru-123',
            'confirm_password' => 'password-baru-123',
        ], $this->authSession('admin', true));

        $result->assertRedirectTo('/');

        $row = $this->db->table('users')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame(0, (int) $row['must_change_password']);
        self::assertTrue(password_verify('password-baru-123', (string) $row['password_hash']));
    }

    /**
     * Memastikan ganti password gagal bila password lama salah.
     */
    public function testChangePasswordRejectsWrongCurrentPassword(): void
    {
        $result = $this->postWithCsrf('change-password', [
            'current_password' => 'salah',
            'new_password'     => 'password-baru-123',
            'confirm_password' => 'password-baru-123',
        ], $this->authSession('admin', true));

        $result->assertRedirectTo('/change-password');
        $result->assertSessionHas('error', 'Password lama tidak sesuai.');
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
    private function postWithCsrf(string $path, array $data = [], array $session = []): TestResponse
    {
        $token = csrf_hash();
        $data['csrf_test_name'] = $token;
        $session['csrf_test_name'] = $token;

        return $this->withSession($session)->post($path, $data);
    }

    /**
     * Membuat isi sesi pengguna yang sudah login.
     *
     * @param string $role               role pengguna uji
     * @param bool   $mustChangePassword penanda wajib ganti password
     *
     * @return array<string, mixed> nilai sesi
     */
    private function authSession(string $role, bool $mustChangePassword): array
    {
        return [
            AuthService::SESSION_KEY => [
                'id'                   => 1,
                'username'             => 'admin',
                'name'                 => 'Admin Uji',
                'role'                 => $role,
                'department_id'        => null,
                'must_change_password' => $mustChangePassword,
            ],
        ];
    }
}
