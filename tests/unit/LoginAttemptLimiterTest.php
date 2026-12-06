<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\LoginAttemptLimiter;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Mock\MockCache;

/**
 * Menguji pembatasan percobaan login tanpa database (acceptance T-003).
 *
 * @internal
 */
final class LoginAttemptLimiterTest extends CIUnitTestCase
{
    /**
     * Memastikan lima kegagalan pertama masih diizinkan dan kegagalan
     * berikutnya ditolak sampai hitungan dihapus.
     *
     * Contoh: 5x password salah -> isLimited() true, setelah clear() false.
     */
    public function testBlocksAfterFiveFailuresUntilCleared(): void
    {
        $limiter = new LoginAttemptLimiter(new MockCache());
        $identity = 'admin|127.0.0.1';

        for ($attempt = 1; $attempt <= LoginAttemptLimiter::MAX_ATTEMPTS; $attempt++) {
            self::assertFalse($limiter->isLimited($identity));
            $limiter->recordFailure($identity);
        }

        self::assertTrue($limiter->isLimited($identity));

        $limiter->clear($identity);

        self::assertFalse($limiter->isLimited($identity));
    }

    /**
     * Memastikan identitas yang berbeda memiliki hitungan yang terpisah.
     */
    public function testDifferentIdentitiesAreCountedSeparately(): void
    {
        $limiter = new LoginAttemptLimiter(new MockCache());

        for ($attempt = 1; $attempt <= LoginAttemptLimiter::MAX_ATTEMPTS; $attempt++) {
            $limiter->recordFailure('admin|127.0.0.1');
        }

        self::assertTrue($limiter->isLimited('admin|127.0.0.1'));
        self::assertFalse($limiter->isLimited('hr|127.0.0.1'));
    }
}
