<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Memverifikasi header keamanan global (acceptance T-030).
 *
 * Header dipasang filter `secureheaders` pada seluruh respons sehingga
 * halaman publik, halaman login, dan endpoint mesin memakai kebijakan yang
 * sama tanpa perlu diulang di setiap controller.
 *
 * @internal
 */
final class SecurityHeadersTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    /**
     * Memastikan header keamanan dasar terpasang pada halaman login.
     */
    public function testLoginPageCarriesSecurityHeaders(): void
    {
        $response = $this->get('login')->response();

        self::assertSame('SAMEORIGIN', $response->getHeaderLine('X-Frame-Options'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('noopen', $response->getHeaderLine('X-Download-Options'));
        self::assertSame('none', $response->getHeaderLine('X-Permitted-Cross-Domain-Policies'));
        self::assertSame('same-origin', $response->getHeaderLine('Referrer-Policy'));
    }
}
