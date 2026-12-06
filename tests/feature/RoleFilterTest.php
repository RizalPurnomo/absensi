<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Memverifikasi RoleFilter pada pipeline HTTP sungguhan (acceptance T-003).
 *
 * @internal
 */
final class RoleFilterTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    /**
     * Membersihkan sesi setelah setiap pengujian.
     */
    protected function tearDown(): void
    {
        $_SESSION = [];

        parent::tearDown();
    }

    /**
     * Memastikan role yang tidak diizinkan menerima HTTP 403 beserta halaman error.
     *
     * Contoh: route `role:admin,hr` diakses supervisor => 403 "Akses ditolak".
     */
    public function testForbiddenRoleGets403(): void
    {
        $result = $this->roleRoute()
            ->withSession($this->authSession('supervisor'))
            ->get('role-test-admin');

        $result->assertStatus(403);
        $result->assertSee('Akses ditolak');
        $result->assertSee('Absensi PKC Matraman');
    }

    /**
     * Memastikan role yang diizinkan dapat melewati filter dan membuka halaman.
     */
    public function testAllowedRoleCanAccess(): void
    {
        $result = $this->roleRoute()
            ->withSession($this->authSession('hr'))
            ->get('role-test-admin');

        $result->assertStatus(200);
    }

    /**
     * Mendaftarkan route uji dengan filter role tanpa mengubah route aplikasi.
     *
     * @return self instance tes yang sudah memakai koleksi route uji
     */
    private function roleRoute(): self
    {
        return $this->withRoutes([
            ['GET', 'role-test-admin', 'Home::index', ['filter' => 'role:admin,hr']],
        ]);
    }

    /**
     * Membuat isi sesi pengguna uji.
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
