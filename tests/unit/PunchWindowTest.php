<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Attendance\PunchWindow;
use App\Domain\Attendance\ShiftSpec;
use CodeIgniter\Test\CIUnitTestCase;
use DateTimeImmutable;

/**
 * Menguji window tap satu tanggal kerja dan pemilihan tap untuk beberapa window (T-017).
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 4.1.
 *
 * @internal
 */
final class PunchWindowTest extends CIUnitTestCase
{
    /**
     * Memastikan window dari shift dibuka sebelum masuk dan ditutup setelah pulang.
     */
    public function testFromShiftUsesShiftWindow(): void
    {
        $window = PunchWindow::fromShift($this->shift(), new DateTimeImmutable('2026-12-07'));

        $this->assertSame('2026-12-07 07:00:00', $window->windowStart->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 18:00:00', $window->windowEnd->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 08:00:00', $window->scheduleStart->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 16:00:00', $window->scheduleEnd->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07', $window->key());
    }

    /**
     * Memastikan window shift lintas hari berakhir pada hari berikutnya.
     */
    public function testFromShiftHandlesOvernightShift(): void
    {
        $window = PunchWindow::fromShift(
            $this->shift(startTime: '22:00:00', endTime: '06:00:00', isOvernight: true),
            new DateTimeImmutable('2026-12-07'),
        );

        $this->assertSame('2026-12-07 21:00:00', $window->windowStart->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 08:00:00', $window->windowEnd->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 06:00:00', $window->scheduleEnd->format('Y-m-d H:i:s'));
    }

    /**
     * Memastikan window hari non-kerja mencakup satu hari penuh.
     */
    public function testForDayOffCoversWholeDay(): void
    {
        $window = PunchWindow::forDayOff(new DateTimeImmutable('2026-12-06'));

        $this->assertSame('2026-12-06 00:00:00', $window->windowStart->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-06 23:59:59', $window->windowEnd->format('Y-m-d H:i:s'));
    }

    /**
     * Memastikan batas window bersifat inklusif dan tap di luar ditolak.
     */
    public function testContainsIsInclusiveAtBothBoundaries(): void
    {
        $window = PunchWindow::fromShift($this->shift(), new DateTimeImmutable('2026-12-07'));

        $this->assertTrue($window->contains(new DateTimeImmutable('2026-12-07 07:00:00')));
        $this->assertTrue($window->contains(new DateTimeImmutable('2026-12-07 18:00:00')));
        $this->assertFalse($window->contains(new DateTimeImmutable('2026-12-07 06:59:59')));
        $this->assertFalse($window->contains(new DateTimeImmutable('2026-12-07 18:00:01')));
    }

    /**
     * Menyusun shift acuan dengan nilai yang dapat diganti.
     *
     * @param string $startTime   jam masuk `HH:MM:SS`
     * @param string $endTime     jam pulang `HH:MM:SS`
     * @param bool   $isOvernight true bila shift lintas hari
     *
     * @return ShiftSpec shift siap pakai dengan window 60 menit sebelum dan 120 menit sesudah
     */
    private function shift(
        string $startTime = '08:00:00',
        string $endTime = '16:00:00',
        bool $isOvernight = false,
    ): ShiftSpec {
        return new ShiftSpec(
            id: 1,
            startTime: $startTime,
            endTime: $endTime,
            isOvernight: $isOvernight,
            checkinOpenBeforeMinutes: 60,
            checkoutCloseAfterMinutes: 120,
            lateToleranceMinutes: 10,
            earlyLeaveToleranceMinutes: 0,
            breakStart: '12:00:00',
            breakMinutes: 60,
            minWorkMinutes: 0,
            overtimeMinMinutes: 30,
            overtimeStepMinutes: 30,
        );
    }
}
