<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filters\RoleFilter;
use App\Services\AuthService;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Menguji RoleFilter tanpa route aplikasi (acceptance T-003).
 *
 * @internal
 */
final class RoleFilterTest extends CIUnitTestCase
{
    /**
     * Mengosongkan sesi setelah setiap pengujian.
     */
    protected function tearDown(): void
    {
        $_SESSION = [];

        parent::tearDown();
    }

    /**
     * Memastikan role yang tidak diizinkan mendapat HTTP 403.
     *
     * Contoh: route mengizinkan admin, pengguna login sebagai supervisor.
     */
    public function testForbiddenRoleGets403(): void
    {
        $_SESSION[AuthService::SESSION_KEY] = $this->sessionUser('supervisor');

        $response = (new RoleFilter())->before($this->request(), ['admin', 'hr']);

        self::assertInstanceOf(ResponseInterface::class, $response);
        self::assertSame(403, $response->getStatusCode());
    }

    /**
     * Memastikan role yang diizinkan melanjutkan request tanpa respons khusus.
     */
    public function testAllowedRolePasses(): void
    {
        $_SESSION[AuthService::SESSION_KEY] = $this->sessionUser('hr');

        $response = (new RoleFilter())->before($this->request(), ['admin', 'hr']);

        self::assertNull($response);
    }

    /**
     * Memastikan route tanpa daftar role menolak akses secara default.
     */
    public function testEmptyArgumentsAreDenied(): void
    {
        $_SESSION[AuthService::SESSION_KEY] = $this->sessionUser('admin');

        $response = (new RoleFilter())->before($this->request(), []);

        self::assertInstanceOf(ResponseInterface::class, $response);
        self::assertSame(403, $response->getStatusCode());
    }

    /**
     * Memastikan pengguna yang belum login diarahkan ke halaman login.
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $response = (new RoleFilter())->before($this->request(), ['admin']);

        self::assertInstanceOf(ResponseInterface::class, $response);
        self::assertSame(302, $response->getStatusCode());
    }

    /**
     * Membuat request minimal untuk pemanggilan filter.
     *
     * @return RequestInterface request dari layanan CI4
     */
    private function request(): RequestInterface
    {
        return service('request');
    }

    /**
     * Membuat isi sesi pengguna uji.
     *
     * @param string $role role pengguna
     *
     * @return array<string, mixed> data sesi pengguna
     */
    private function sessionUser(string $role): array
    {
        return [
            'id'                   => 1,
            'username'             => 'user',
            'name'                 => 'User Uji',
            'role'                 => $role,
            'department_id'        => null,
            'must_change_password' => false,
        ];
    }
}
