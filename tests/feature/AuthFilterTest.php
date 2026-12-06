<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Memverifikasi AuthFilter mengarahkan pengguna yang belum login.
 *
 * @internal
 */
final class AuthFilterTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    /**
     * Memastikan akses ke dashboard tanpa sesi login diarahkan ke halaman login.
     */
    public function testUnauthenticatedUserIsRedirectedToLogin(): void
    {
        $result = $this->get('/');

        $result->assertRedirectTo('/login');
    }
}
