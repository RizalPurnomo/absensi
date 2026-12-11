<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Attendance\Minutes;
use CodeIgniter\Test\CIUnitTestCase;
use DateTimeImmutable;

/**
 * Menguji selisih menit bertanda dengan detik yang diabaikan (acceptance T-016).
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 1.
 *
 * @internal
 */
final class MinutesTest extends CIUnitTestCase
{
    /**
     * Memastikan selisih positif dihitung per menit utuh, bukan per detik.
     */
    public function testReturnsPositiveDifferenceIgnoringSeconds(): void
    {
        $from = new DateTimeImmutable('2026-12-07 08:00:00');
        $to   = new DateTimeImmutable('2026-12-07 08:10:59');

        $this->assertSame(10, Minutes::between($from, $to));
    }

    /**
     * Memastikan selisih negatif bila waktu akhir mendahului waktu awal.
     */
    public function testReturnsNegativeDifference(): void
    {
        $from = new DateTimeImmutable('2026-12-07 16:05:30');
        $to   = new DateTimeImmutable('2026-12-07 16:00:45');

        $this->assertSame(-5, Minutes::between($from, $to));
    }

    /**
     * Memastikan dua waktu dalam menit yang sama menghasilkan nol.
     */
    public function testSameMinuteReturnsZero(): void
    {
        $from = new DateTimeImmutable('2026-12-07 08:00:01');
        $to   = new DateTimeImmutable('2026-12-07 08:00:59');

        $this->assertSame(0, Minutes::between($from, $to));
    }

    /**
     * Memastikan selisih lintas tengah malam tetap dihitung benar.
     */
    public function testHandlesMidnightCrossing(): void
    {
        $from = new DateTimeImmutable('2026-12-07 22:00:00');
        $to   = new DateTimeImmutable('2026-12-08 06:10:00');

        $this->assertSame(490, Minutes::between($from, $to));
    }

    /**
     * Memastikan detik pada kedua sisi tidak memengaruhi hasil akhir.
     */
    public function testTruncatesSecondsOnBothSides(): void
    {
        $from = new DateTimeImmutable('2026-12-07 08:00:59');
        $to   = new DateTimeImmutable('2026-12-07 08:05:01');

        $this->assertSame(5, Minutes::between($from, $to));
    }
}
