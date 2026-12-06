<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Memverifikasi halaman awal aplikasi dapat diakses (acceptance criteria T-001).
 *
 * @internal
 */
final class HomePageTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    /**
     * Memastikan route `/` mengalihkan pengguna anonim ke halaman login.
     *
     * Acceptance T-003: akses tanpa login diarahkan ke login.
     */
    public function testHomePageRedirectsGuestsToLogin(): void
    {
        $result = $this->get('/');

        $result->assertRedirectTo('/login');
    }
}
