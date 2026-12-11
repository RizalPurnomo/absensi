<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Utilitas selisih waktu dalam menit untuk seluruh perhitungan absensi.
 *
 * Layer: Domain (PHP murni). Detik sengaja diabaikan: kedua waktu dipotong ke
 * batas menit sebelum dibandingkan (BUSINESS_RULES bagian 1).
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 1.
 */
final class Minutes
{
    /** Jumlah detik dalam satu menit. */
    private const SECONDS_PER_MINUTE = 60;

    /**
     * Menghitung selisih menit bertanda dari satu waktu ke waktu lain.
     *
     * Kedua waktu dipotong ke batas menit (detik dibuang) lebih dahulu, lalu
     * selisihnya dihitung. Hasil positif berarti `$to` setelah `$from`.
     *
     * @param DateTimeImmutable $from waktu awal
     * @param DateTimeImmutable $to   waktu akhir
     *
     * @return int selisih menit; positif bila `$to` setelah `$from`, negatif bila sebelumnya
     *
     * Contoh: 08:00:00 ke 08:10:59 = 10 (detik diabaikan); 16:05 ke 16:00 = -5.
     */
    public static function between(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        return intdiv($to->getTimestamp(), self::SECONDS_PER_MINUTE)
            - intdiv($from->getTimestamp(), self::SECONDS_PER_MINUTE);
    }
}
