<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Attendance\Policy;
use App\Domain\Attendance\PunchResolver;
use App\Domain\Attendance\PunchWindow;
use App\Domain\Attendance\ShiftSpec;
use CodeIgniter\Test\CIUnitTestCase;
use DateTimeImmutable;

/**
 * Menguji penyaringan, deduplikasi, dan pembagian tap antar-window (T-017).
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 4.1.
 *
 * @internal
 */
final class PunchResolverTest extends CIUnitTestCase
{
    /**
     * Memastikan tap yang berjarak kurang dari 5 menit dibuang (dedup default).
     */
    public function testResolveDedupesTapsWithinFiveMinutes(): void
    {
        $resolver = $this->resolver();
        $punches  = [
            new DateTimeImmutable('2026-12-07 08:00:00'),
            new DateTimeImmutable('2026-12-07 08:03:00'),
            new DateTimeImmutable('2026-12-07 16:00:00'),
        ];

        $resolved = $resolver->resolve(
            $punches,
            new DateTimeImmutable('2026-12-07 05:00:00'),
            new DateTimeImmutable('2026-12-07 22:00:00'),
        );

        $this->assertSame(
            ['2026-12-07 08:00:00', '2026-12-07 16:00:00'],
            $this->formatted($resolved),
        );
    }

    /**
     * Memastikan tap tepat 5 menit setelah tap sebelumnya tetap dipertahankan.
     */
    public function testResolveKeepsTapExactlyAtDedupeDistance(): void
    {
        $resolved = $this->resolver()->resolve(
            [
                new DateTimeImmutable('2026-12-07 08:00:00'),
                new DateTimeImmutable('2026-12-07 08:05:00'),
            ],
            new DateTimeImmutable('2026-12-07 05:00:00'),
            new DateTimeImmutable('2026-12-07 22:00:00'),
        );

        $this->assertSame(
            ['2026-12-07 08:00:00', '2026-12-07 08:05:00'],
            $this->formatted($resolved),
        );
    }

    /**
     * Memastikan tap di luar window dibuang walaupun masih di tanggal yang sama.
     */
    public function testResolveDropsPunchesOutsideWindow(): void
    {
        $resolved = $this->resolver()->resolve(
            [
                new DateTimeImmutable('2026-12-07 04:59:00'),
                new DateTimeImmutable('2026-12-07 05:00:00'),
                new DateTimeImmutable('2026-12-07 22:00:00'),
                new DateTimeImmutable('2026-12-07 22:01:00'),
            ],
            new DateTimeImmutable('2026-12-07 05:00:00'),
            new DateTimeImmutable('2026-12-07 22:00:00'),
        );

        $this->assertSame(
            ['2026-12-07 05:00:00', '2026-12-07 22:00:00'],
            $this->formatted($resolved),
        );
    }

    /**
     * Memastikan tap yang datang tidak berurutan tetap diurutkan naik.
     */
    public function testResolveSortsUnorderedPunches(): void
    {
        $resolved = $this->resolver()->resolve(
            [
                new DateTimeImmutable('2026-12-07 16:00:00'),
                new DateTimeImmutable('2026-12-07 08:00:00'),
            ],
            new DateTimeImmutable('2026-12-07 05:00:00'),
            new DateTimeImmutable('2026-12-07 22:00:00'),
        );

        $this->assertSame(
            ['2026-12-07 08:00:00', '2026-12-07 16:00:00'],
            $this->formatted($resolved),
        );
    }

    /**
     * Memastikan shift malam mengklaim tap sebelum tengah malam dan setelahnya.
     */
    public function testNightShiftClaimsPunchesAroundMidnight(): void
    {
        $window = PunchWindow::fromShift(
            $this->shift('22:00:00', '06:00:00', true),
            new DateTimeImmutable('2026-12-04'),
        );

        $groups = $this->resolver()->resolveAcross(
            [
                new DateTimeImmutable('2026-12-04 21:50:00'),
                new DateTimeImmutable('2026-12-05 06:10:00'),
            ],
            [$window],
        );

        $this->assertSame(
            ['2026-12-04 21:50:00', '2026-12-05 06:10:00'],
            $this->formatted($groups['2026-12-04']),
        );
    }

    /**
     * Memastikan tap pada window tumpang tindih diklaim tanggal dengan batas jadwal terdekat.
     */
    public function testOverlappingWindowsClaimTapByNearestBoundary(): void
    {
        $night   = PunchWindow::fromShift(
            $this->shift('22:00:00', '06:00:00', true),
            new DateTimeImmutable('2026-12-07'),
        );
        $morning = PunchWindow::fromShift(
            $this->shift('08:00:00', '16:00:00', false),
            new DateTimeImmutable('2026-12-08'),
        );

        $groups = $this->resolver()->resolveAcross(
            [
                new DateTimeImmutable('2026-12-07 21:50:00'),
                new DateTimeImmutable('2026-12-08 06:10:00'),
                new DateTimeImmutable('2026-12-08 06:12:00'),
                new DateTimeImmutable('2026-12-08 07:55:00'),
            ],
            [$night, $morning],
        );

        $this->assertSame(
            ['2026-12-07 21:50:00', '2026-12-08 06:10:00'],
            $this->formatted($groups['2026-12-07']),
        );
        $this->assertSame(
            ['2026-12-08 07:55:00'],
            $this->formatted($groups['2026-12-08']),
        );
    }

    /**
     * Memastikan tap yang berjarak sama ke dua tanggal jatuh ke tanggal yang lebih awal.
     */
    public function testOverlappingWindowsGiveTieToEarlierDate(): void
    {
        $night = PunchWindow::fromShift(
            $this->shift('22:00:00', '06:00:00', true),
            new DateTimeImmutable('2026-12-07'),
        );
        $early = PunchWindow::fromShift(
            $this->shift('06:00:00', '14:00:00', false),
            new DateTimeImmutable('2026-12-08'),
        );

        $groups = $this->resolver()->resolveAcross(
            [new DateTimeImmutable('2026-12-08 06:00:00')],
            [$night, $early],
        );

        $this->assertSame(['2026-12-08 06:00:00'], $this->formatted($groups['2026-12-07']));
        $this->assertSame([], $groups['2026-12-08']);
    }

    /**
     * Memastikan tap di luar seluruh window tidak masuk ke tanggal mana pun.
     */
    public function testTapOutsideAllWindowsIsDiscarded(): void
    {
        $window = PunchWindow::fromShift($this->shift(), new DateTimeImmutable('2026-12-07'));

        $groups = $this->resolver()->resolveAcross(
            [new DateTimeImmutable('2026-12-07 04:00:00')],
            [$window],
        );

        $this->assertSame([], $groups['2026-12-07']);
    }

    /**
     * Memastikan setiap tanggal selalu muncul pada hasil walaupun tanpa tap.
     */
    public function testEveryWindowIsPresentInResult(): void
    {
        $windows = [
            PunchWindow::fromShift($this->shift(), new DateTimeImmutable('2026-12-07')),
            PunchWindow::forDayOff(new DateTimeImmutable('2026-12-06')),
        ];

        $groups = $this->resolver()->resolveAcross([], $windows);

        $this->assertSame(['2026-12-07', '2026-12-06'], array_keys($groups));
    }

    /**
     * Membuat resolver dengan kebijakan dedup bawaan 5 menit.
     *
     * @return PunchResolver resolver siap pakai
     */
    private function resolver(): PunchResolver
    {
        return new PunchResolver(new Policy(punchDedupeMinutes: 5));
    }

    /**
     * Menyusun shift acuan dengan window 60 menit sebelum dan 120 menit sesudah.
     *
     * @param string $startTime   jam masuk `HH:MM:SS`
     * @param string $endTime     jam pulang `HH:MM:SS`
     * @param bool   $isOvernight true bila shift lintas hari
     *
     * @return ShiftSpec shift siap pakai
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

    /**
     * Mengubah daftar waktu menjadi daftar teks `Y-m-d H:i:s`.
     *
     * @param list<DateTimeImmutable> $times daftar waktu
     *
     * @return list<string> daftar waktu terformat
     */
    private function formatted(array $times): array
    {
        return array_map(
            static fn (DateTimeImmutable $time): string => $time->format('Y-m-d H:i:s'),
            $times,
        );
    }
}
