<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Config\App;

/**
 * Memverifikasi konfigurasi dasar aplikasi yang ditetapkan pada task T-001.
 *
 * @internal
 */
final class AppConfigTest extends CIUnitTestCase
{
    /**
     * Memastikan zona waktu aplikasi mengikuti AGENTS.md §1.7.
     *
     * Contoh: nilai konfigurasi `appTimezone` adalah 'Asia/Jakarta'.
     */
    public function testApplicationTimezoneIsJakarta(): void
    {
        self::assertSame('Asia/Jakarta', (new App())->appTimezone);
    }
}
