<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Schedule\PatternCycle;
use CodeIgniter\Test\CIUnitTestCase;
use DateTimeImmutable;

/**
 * Menguji pemetaan indeks hari pola mingguan dan rotasi (T-015).
 *
 * Kelas ini murni tanpa database sehingga aturan Senin = 0, rotasi modulo,
 * batas siklus, label, dan deskripsi dapat diuji cepat.
 *
 * @internal
 */
final class PatternCycleTest extends CIUnitTestCase
{
    /**
     * Memastikan pola mingguan memakai indeks ISO-8601 berbasis Senin.
     */
    public function testWeeklyPatternUsesMondayBasedIndex(): void
    {
        $monday = new DateTimeImmutable('2026-12-07');

        $expected = [
            '2026-12-07' => 0,
            '2026-12-08' => 1,
            '2026-12-09' => 2,
            '2026-12-10' => 3,
            '2026-12-11' => 4,
            '2026-12-12' => 5,
            '2026-12-13' => 6,
        ];

        foreach ($expected as $date => $index) {
            $this->assertSame(
                $index,
                PatternCycle::indexFor(new DateTimeImmutable($date), $monday, PatternCycle::WEEKLY_DAYS),
                'Tanggal ' . $date . ' harus memakai indeks ' . $index . '.',
            );
        }
    }

    /**
     * Memastikan rotasi tiga hari berulang setiap tiga hari sejak tanggal mulai.
     */
    public function testThreeDayRotationRepeatsFromEffectiveDate(): void
    {
        $start = new DateTimeImmutable('2026-12-07');

        $this->assertSame(0, PatternCycle::indexFor(new DateTimeImmutable('2026-12-07'), $start, 3));
        $this->assertSame(1, PatternCycle::indexFor(new DateTimeImmutable('2026-12-08'), $start, 3));
        $this->assertSame(2, PatternCycle::indexFor(new DateTimeImmutable('2026-12-09'), $start, 3));
        $this->assertSame(0, PatternCycle::indexFor(new DateTimeImmutable('2026-12-10'), $start, 3));
        $this->assertSame(1, PatternCycle::indexFor(new DateTimeImmutable('2026-12-11'), $start, 3));
        $this->assertSame(2, PatternCycle::indexFor(new DateTimeImmutable('2026-12-12'), $start, 3));
    }

    /**
     * Memastikan awal pola mingguan hanya hari Senin dan siklus dibatasi 1-31.
     */
    public function testWeeklyStartAndCycleBounds(): void
    {
        $this->assertTrue(PatternCycle::isWeeklyStart(new DateTimeImmutable('2026-12-07')));
        $this->assertFalse(PatternCycle::isWeeklyStart(new DateTimeImmutable('2026-12-08')));

        $this->assertFalse(PatternCycle::isValidCycle(0));
        $this->assertTrue(PatternCycle::isValidCycle(1));
        $this->assertTrue(PatternCycle::isValidCycle(31));
        $this->assertFalse(PatternCycle::isValidCycle(32));
    }

    /**
     * Memastikan label mingguan memakai nama hari dan rotasi memakai nomor urut.
     */
    public function testLabelsAndDescription(): void
    {
        $weekly = PatternCycle::labels(7);

        $this->assertSame('Senin', $weekly[0]);
        $this->assertSame('Minggu', $weekly[6]);

        $rotation = PatternCycle::labels(3);

        $this->assertSame(['Hari ke-1', 'Hari ke-2', 'Hari ke-3'], array_values($rotation));

        $this->assertSame('Mingguan', PatternCycle::describe(7));
        $this->assertSame('Rotasi 3 hari', PatternCycle::describe(3));
    }
}
