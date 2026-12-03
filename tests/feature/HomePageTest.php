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
     * Memastikan route `/` merespons HTTP 200 dan menampilkan halaman sambutan.
     *
     * Contoh: GET / => 200 dengan teks "Welcome to CodeIgniter".
     */
    public function testHomePageRendersSuccessfully(): void
    {
        $result = $this->get('/');

        $result->assertStatus(200);
        $result->assertSee('Welcome to CodeIgniter');
    }
}
