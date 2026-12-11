<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Satu window tap milik sebuah tanggal kerja.
 *
 * Layer: Domain. Window menentukan tap mana yang mungkin dihitung untuk satu
 * hari, sedangkan `scheduleStart`/`scheduleEnd` dipakai untuk memilih tanggal
 * pemilik tap ketika dua window saling tumpang tindih (BUSINESS_RULES bagian
 * 4.1).
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 4.1.
 */
final readonly class PunchWindow
{
    /**
     * @param DateTimeImmutable $workDate      tanggal kerja (jam 00:00:00)
     * @param DateTimeImmutable $windowStart   awal window tap (inklusif)
     * @param DateTimeImmutable $windowEnd     akhir window tap (inklusif)
     * @param DateTimeImmutable $scheduleStart jam masuk resmi shift pada tanggal kerja
     * @param DateTimeImmutable $scheduleEnd   jam pulang resmi shift pada tanggal kerja
     */
    public function __construct(
        public DateTimeImmutable $workDate,
        public DateTimeImmutable $windowStart,
        public DateTimeImmutable $windowEnd,
        public DateTimeImmutable $scheduleStart,
        public DateTimeImmutable $scheduleEnd,
    ) {
    }

    /**
     * Membuat window dari aturan shift pada satu tanggal kerja.
     *
     * @param ShiftSpec         $shift    shift yang berlaku
     * @param DateTimeImmutable $workDate tanggal kerja (jam 00:00:00)
     *
     * @return self window tap shift tersebut
     *
     * Contoh: shift 08:00-16:00 buka 180/tutup 360 => window 05:00-22:00.
     */
    public static function fromShift(ShiftSpec $shift, DateTimeImmutable $workDate): self
    {
        [$windowStart, $windowEnd] = $shift->windowOn($workDate);

        return new self(
            $workDate,
            $windowStart,
            $windowEnd,
            $shift->startOn($workDate),
            $shift->endOn($workDate),
        );
    }

    /**
     * Membuat window hari non-kerja: 00:00:00 sampai 23:59:59.
     *
     * @param DateTimeImmutable $workDate tanggal kerja (jam 00:00:00)
     *
     * @return self window satu hari penuh
     */
    public static function forDayOff(DateTimeImmutable $workDate): self
    {
        $start = $workDate->setTime(0, 0, 0);
        $end   = $workDate->setTime(23, 59, 59);

        return new self($workDate, $start, $end, $start, $end);
    }

    /**
     * Kunci tanggal kerja dalam format penyimpanan.
     *
     * @return string tanggal kerja `Y-m-d`
     */
    public function key(): string
    {
        return $this->workDate->format('Y-m-d');
    }

    /**
     * Memeriksa apakah sebuah tap berada di dalam window (batas inklusif).
     *
     * @param DateTimeImmutable $punch waktu tap
     *
     * @return bool true bila tap termasuk window ini
     */
    public function contains(DateTimeImmutable $punch): bool
    {
        return $punch >= $this->windowStart && $punch <= $this->windowEnd;
    }

    /**
     * Menghitung jarak menit tap ke batas jadwal terdekat (jam masuk atau pulang).
     *
     * Detik diabaikan melalui `Minutes::between()` sesuai BUSINESS_RULES
     * bagian 1. Nilai lebih kecil berarti tanggal ini lebih berhak atas tap.
     *
     * @param DateTimeImmutable $punch waktu tap
     *
     * @return int jarak absolut dalam menit ke batas jadwal terdekat
     */
    public function boundaryDistanceMinutes(DateTimeImmutable $punch): int
    {
        return min(
            abs(Minutes::between($this->scheduleStart, $punch)),
            abs(Minutes::between($this->scheduleEnd, $punch)),
        );
    }
}
