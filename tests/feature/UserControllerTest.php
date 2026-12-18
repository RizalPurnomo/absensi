<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use CodeIgniter\Test\TestResponse;
use Config\Services;

/**
 * Menguji halaman manajemen akun pengguna (T-036).
 *
 * @internal
 */
final class UserControllerTest extends CIUnitTestCase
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
    private const NOW = '2026-12-18 00:00:00';

    /**
     * Menyiapkan departemen dan akun untuk seluruh tes.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Services::injectMock('cache', new MockCache());

        $this->db->table('departments')->insertBatch([
            ['id' => 1, 'parent_id' => null, 'code' => 'OPS', 'name' => 'Operasional', 'created_at' => self::NOW],
            ['id' => 2, 'parent_id' => null, 'code' => 'HRD', 'name' => 'SDM', 'created_at' => self::NOW],
        ]);

        $this->db->table('users')->insertBatch([
            [
                'id'                   => 1,
                'username'             => 'adminuji',
                'password_hash'        => password_hash('rahasia123', PASSWORD_DEFAULT),
                'must_change_password' => 0,
                'name'                 => 'Admin Uji',
                'role'                 => 'admin',
                'department_id'        => null,
                'is_active'            => 1,
                'created_at'           => self::NOW,
            ],
            [
                'id'                   => 2,
                'username'             => 'supervisori',
                'password_hash'        => password_hash('rahasia123', PASSWORD_DEFAULT),
                'must_change_password' => 0,
                'name'                 => 'Supervisor Satu',
                'role'                 => 'supervisor',
                'department_id'        => 1,
                'is_active'            => 1,
                'created_at'           => self::NOW,
            ],
        ]);
    }

    /**
     * Memastikan tamu diarahkan ke halaman login.
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('users')->assertRedirectTo('/login');
    }

    /**
     * Memastikan halaman pengguna hanya dapat diakses admin.
     */
    public function testOnlyAdminCanAccessUsersPage(): void
    {
        $this->getWithSession('users', 'hr')->assertStatus(403);
        $this->getWithSession('users', 'supervisor')->assertStatus(403);
        $this->getWithSession('users', 'admin')->assertStatus(200);
    }

    /**
     * Memastikan pencarian daftar akun memakai filter server.
     */
    public function testIndexFiltersAccounts(): void
    {
        $response = $this->getWithSession('users?q=supervisori', 'admin');

        $response->assertStatus(200);
        $response->assertSee('supervisori');
        $response->assertDontSee('adminuji');
    }

    /**
     * Memastikan akun baru tersimpan dengan hash password dan tanpa rahasia di audit.
     */
    public function testCreateUserHashesPasswordAndAuditsSafely(): void
    {
        $response = $this->postWithCsrf('users', [
            'username'        => 'hrbaru',
            'name'            => 'HR Baru',
            'role'            => 'hr',
            'department_id'   => '2',
            'password'        => 'rahasia321',
            'confirm_password' => 'rahasia321',
        ], $this->authSession('admin'));

        $response->assertRedirectTo(site_url('users'));

        $user = $this->db->table('users')->where('username', 'hrbaru')->get()->getRowArray();
        self::assertIsArray($user);
        self::assertNotSame('rahasia321', $user['password_hash']);
        self::assertTrue(password_verify('rahasia321', (string) $user['password_hash']));
        self::assertSame(1, (int) $user['must_change_password']);

        $audit = $this->db->table('audit_logs')->where('entity', 'users')->get()->getResultArray();
        self::assertCount(1, $audit);
        self::assertStringNotContainsString('rahasia321', json_encode($audit, JSON_THROW_ON_ERROR));
    }

    /**
     * Memastikan username ganda ditolak.
     */
    public function testDuplicateUsernameIsRejected(): void
    {
        $response = $this->postWithCsrf('users', [
            'username'        => 'supervisori',
            'name'            => 'Duplikat',
            'role'            => 'hr',
            'department_id'   => '',
            'password'        => 'rahasia321',
            'confirm_password' => 'rahasia321',
        ], $this->authSession('admin'));

        $response->assertRedirectTo(site_url('users/new'));
        self::assertSame(2, $this->db->table('users')->countAllResults());
    }

    /**
     * Memastikan supervisor wajib memiliki departemen valid.
     */
    public function testSupervisorRequiresDepartment(): void
    {
        $response = $this->postWithCsrf('users', [
            'username'        => 'supervisorbaru',
            'name'            => 'Supervisor Baru',
            'role'            => 'supervisor',
            'department_id'   => '',
            'password'        => 'rahasia321',
            'confirm_password' => 'rahasia321',
        ], $this->authSession('admin'));

        $response->assertRedirectTo(site_url('users/new'));
        self::assertSame(2, $this->db->table('users')->countAllResults());
    }

    /**
     * Memastikan password lama dipertahankan saat password form dikosongkan.
     */
    public function testUpdateWithoutPasswordKeepsExistingHash(): void
    {
        $before = $this->db->table('users')->where('id', 2)->get()->getRowArray();
        self::assertIsArray($before);

        $response = $this->postWithCsrf('users/2', [
            'username'        => 'supervisori',
            'name'            => 'Supervisor Diubah',
            'role'            => 'supervisor',
            'department_id'   => '2',
            'password'        => '',
            'confirm_password' => '',
        ], $this->authSession('admin'));

        $response->assertRedirectTo(site_url('users'));

        $after = $this->db->table('users')->where('id', 2)->get()->getRowArray();
        self::assertIsArray($after);
        self::assertSame($before['password_hash'], $after['password_hash']);
        self::assertSame('Supervisor Diubah', $after['name']);
        self::assertSame(2, (int) $after['department_id']);
    }

    /**
     * Memastikan admin tidak dapat menurunkan peran akunnya sendiri.
     */
    public function testAdminCannotDemoteSelf(): void
    {
        $response = $this->postWithCsrf('users/1', [
            'username'        => 'adminuji',
            'name'            => 'Admin Uji',
            'role'            => 'hr',
            'department_id'   => '',
            'password'        => '',
            'confirm_password' => '',
        ], $this->authSession('admin'));

        $response->assertRedirectTo(site_url('users/1/edit'));
        self::assertSame('admin', $this->db->table('users')->where('id', 1)->get()->getRowArray()['role']);
    }

    /**
     * Memastikan admin tidak dapat menonaktifkan akunnya sendiri.
     */
    public function testAdminCannotDeactivateSelf(): void
    {
        $response = $this->postWithCsrf('users/1/deactivate', [], $this->authSession('admin'));

        $response->assertRedirectTo(site_url('users'));
        self::assertSame(1, (int) $this->db->table('users')->where('id', 1)->get()->getRowArray()['is_active']);
    }

    /**
     * Memastikan akun lain dapat dinonaktifkan dan diaktifkan kembali.
     */
    public function testActivateAndDeactivateAnotherUser(): void
    {
        $this->postWithCsrf('users/2/deactivate', [], $this->authSession('admin'))
            ->assertRedirectTo(site_url('users'));
        self::assertSame(0, (int) $this->db->table('users')->where('id', 2)->get()->getRowArray()['is_active']);

        $this->postWithCsrf('users/2/activate', [], $this->authSession('admin'))
            ->assertRedirectTo(site_url('users'));
        self::assertSame(1, (int) $this->db->table('users')->where('id', 2)->get()->getRowArray()['is_active']);
    }

    /**
     * Memastikan akun yang tidak ada menghasilkan halaman tidak ditemukan.
     */
    public function testEditingUnknownUserReturnsNotFound(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->getWithSession('users/999/edit', 'admin');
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
                'username'             => 'adminuji',
                'name'                 => 'Admin Uji',
                'role'                 => $role,
                'department_id'        => null,
                'must_change_password' => false,
            ],
        ];
    }
}
