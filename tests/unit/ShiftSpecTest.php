<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Attendance\ShiftSpec;
use CodeIgniter\Test\CIUnitTestCase;
use DateTimeImmutable;

/**
 * Menguji perhitungan waktu absolut dan window tap sebuah shift (T-016).
 *
 * Shift acuan: 08:00-16:00, window buka 180 menit dan tutup 360 menit,
 * istirahat 12:00 selama 60 menit.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 4.1 dan 4.4.
 *
 * @internal
 */
final class ShiftSpecTest extends CIUnitTestCase
{
    /** Tanggal kerja acuan. */
    private const WORK_DATE = '2026-12-07';

    /**
     * Memastikan jam masuk dan pulang shift normal berada pada tanggal kerja.
     */
    public function testStartAndEndOnSameDayShift(): void
    {
        $shift = $this->shift();

        $this->assertSame(
            '2026-12-07 08:00:00',
            $shift->startOn($this->workDate())->format('Y-m-d H:i:s'),
        );
        $this->assertSame(
            '2026-12-07 16:00:00',
            $shift->endOn($this->workDate())->format('Y-m-d H:i:s'),
        );
    }

    /**
     * Memastikan jam pulang shift lintas hari jatuh satu hari setelahnya.
     */
    public function testEndOnOvernightShiftMovesToNextDay(): void
    {
        $shift = $this->shift(startTime: '22:00:00', endTime: '06:00:00', isOvernight: true);

        $this->assertSame(
            '2026-12-08 06:00:00',
            $shift->endOn($this->workDate())->format('Y-m-d H:i:s'),
        );
    }

    /**
     * Memastikan window tap dibuka sebelum masuk dan ditutup setelah pulang.
     */
    public function testWindowOnExtendsAroundShift(): void
    {
        [$start, $end] = $this->shift()->windowOn($this->workDate());

        $this->assertSame('2026-12-07 05:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 22:00:00', $end->format('Y-m-d H:i:s'));
    }

    /**
     * Memastikan jendela istirahat dihitung pada tanggal kerja yang sama.
     */
    public function testBreakWindowOnSameDayShift(): void
    {
        $break = $this->shift()->breakWindowOn($this->workDate());

        $this->assertNotNull($break);
        $this->assertSame('2026-12-07 12:00:00', $break[0]->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 13:00:00', $break[1]->format('Y-m-d H:i:s'));
    }

    /**
     * Memastikan istirahat setelah tengah malam digeser ke hari berikutnya.
     */
    public function testBreakWindowOnOvernightShiftMovesAfterMidnight(): void
    {
        $shift = $this->shift(
            startTime: '22:00:00',
            endTime: '06:00:00',
            isOvernight: true,
            breakStart: '02:00:00',
            breakMinutes: 30,
        );

        $break = $shift->breakWindowOn($this->workDate());

        $this->assertNotNull($break);
        $this->assertSame('2026-12-08 02:00:00', $break[0]->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 02:30:00', $break[1]->format('Y-m-d H:i:s'));
    }

    /**
     * Memastikan shift tanpa istirahat atau durasi nol tidak punya jendela istirahat.
     */
    public function testBreakWindowIsNullWithoutBreak(): void
    {
        $this->assertNull($this->shift(breakStart: null)->breakWindowOn($this->workDate()));
        $this->assertNull($this->shift(breakMinutes: 0)->breakWindowOn($this->workDate()));
    }

    /**
     * Membuat tanggal kerja acuan pada tengah malam.
     *
     * @return DateTimeImmutable tanggal kerja 2026-12-07 00:00:00
     */
    private function workDate(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::WORK_DATE);
    }

    /**
     * Menyusun shift acuan dengan nilai yang dapat diganti.
     *
     * @param string      $startTime    jam masuk `HH:MM:SS`
     * @param string      $endTime      jam pulang `HH:MM:SS`
     * @param bool        $isOvernight  true bila shift lintas hari
     * @param string|null $breakStart   jam istirahat, atau null
     * @param int         $breakMinutes durasi istirahat
     *
     * @return ShiftSpec shift siap pakai
     */
    private function shift(
        string $startTime = '08:00:00',
        string $endTime = '16:00:00',
        bool $isOvernight = false,
        ?string $breakStart = '12:00:00',
        int $breakMinutes = 60,
    ): ShiftSpec {
        return new ShiftSpec(
            id: 1,
            startTime: $startTime,
            endTime: $endTime,
            isOvernight: $isOvernight,
            checkinOpenBeforeMinutes: 180,
            checkoutCloseAfterMinutes: 360,
            lateToleranceMinutes: 10,
            earlyLeaveToleranceMinutes: 0,
            breakStart: $breakStart,
            breakMinutes: $breakMinutes,
            minWorkMinutes: 0,
            overtimeMinMinutes: 30,
            overtimeStepMinutes: 30,
        );
    }
}
