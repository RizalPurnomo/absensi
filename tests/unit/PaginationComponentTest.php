<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;

/**
 * Menguji template paginasi Bootstrap 5 (acceptance T-004).
 *
 * @internal
 */
final class PaginationComponentTest extends CIUnitTestCase
{
    /**
     * Memastikan halaman aktif, tombol sebelumnya, dan berikutnya dirender.
     */
    public function testRendersBootstrapPaginationForMultiplePages(): void
    {
        $html = Services::pager(null, null, false)->makeLinks(2, 25, 120, 'bootstrap_full');

        self::assertStringContainsString('pagination', $html);
        self::assertStringContainsString('page-item active', $html);
        self::assertStringContainsString('aria-current="page"', $html);
        self::assertStringContainsString('Sebelumnya', $html);
        self::assertStringContainsString('Berikutnya', $html);
        self::assertStringContainsString('page=3', $html);
    }

    /**
     * Memastikan paginasi tidak dirender bila hanya ada satu halaman.
     */
    public function testDoesNotRenderForSinglePage(): void
    {
        $html = Services::pager(null, null, false)->makeLinks(1, 25, 10, 'bootstrap_full');

        self::assertStringNotContainsString('<nav', $html);
        self::assertStringNotContainsString('pagination', $html);
    }
}
