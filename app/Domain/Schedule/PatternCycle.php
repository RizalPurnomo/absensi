<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

use DateTimeImmutable;

/**
 * Aturan indeks hari pada pola jadwal mingguan dan rotasi.
 *
 * Layer: Domain. Kelas murni tanpa dependensi CodeIgniter/database sehingga
 * generator dan pengujian dapat memakai aturan yang sama.
 *
 * Aturan bisnis: docs/DATABASE.md (`day_index` 0-based) dan docs/TASKS.md
 * T-015 (pola mingguan berbasis Senin serta rotasi N hari).
 */
final class PatternCycle
{
    /** Panjang siklus pola mingguan. */
    public const WEEKLY_DAYS = 7;

    /** Batas atas siklus rotasi yang diterima. */
    public const MAX_CYCLE_DAYS = 31;

    /** Batas bawah siklus rotasi yang diterima. */
    public const MIN_CYCLE_DAYS = 1;

    /**
     * Menghitung indeks hari pola untuk satu tanggal.
     *
     * Pola mingguan selalu memakai indeks ISO-8601: Senin = 0 sampai
     * Minggu = 6, sehingga `effective_from` wajib hari Senin. Pola rotasi
     * memakai selisih hari sejak `effective_from` modulo panjang siklus.
     *
     * @param DateTimeImmutable $date        tanggal yang dihitung
     * @param DateTimeImmutable $effectiveFrom tanggal mulai pola (tidak boleh setelah $date)
     * @param int               $cycleDays   panjang siklus, 1-31
     *
     * @return int indeks hari 0-based
     *
     * Contoh: tanggal Senin 2026-12-07 pada pola mingguan => 0;
     * tanggal 2026-12-10 pada rotasi 3 hari mulai 2026-12-07 => 0.
     */
    public static function indexFor(
        DateTimeImmutable $date,
        DateTimeImmutable $effectiveFrom,
        int $cycleDays,
    ): int {
        if ($cycleDays === self::WEEKLY_DAYS) {
            return (int) $date->format('N') - 1;
        }

        $elapsedDays = (int) $effectiveFrom->diff($date)->days;

        return $elapsedDays % $cycleDays;
    }

    /**
     * Memeriksa apakah tanggal boleh menjadi awal pola mingguan (hari Senin).
     *
     * @param DateTimeImmutable $date tanggal mulai pola
     *
     * @return bool true bila tanggal jatuh pada hari Senin
     */
    public static function isWeeklyStart(DateTimeImmutable $date): bool
    {
        return $date->format('N') === '1';
    }

    /**
     * Memeriksa apakah panjang siklus berada pada rentang yang didukung.
     *
     * @param int $cycleDays panjang siklus yang diperiksa
     *
     * @return bool true bila 1-31 hari
     */
    public static function isValidCycle(int $cycleDays): bool
    {
        return $cycleDays >= self::MIN_CYCLE_DAYS && $cycleDays <= self::MAX_CYCLE_DAYS;
    }

    /**
     * Menyusun label hari untuk formulir pola.
     *
     * Pola mingguan memakai nama hari Indonesia berbasis Senin; pola rotasi
     * memakai nomor urut hari agar tidak menyesatkan.
     *
     * @param int $cycleDays panjang siklus 1-31
     *
     * @return array<int, string> label berindeks 0-based
     */
    public static function labels(int $cycleDays): array
    {
        if ($cycleDays === self::WEEKLY_DAYS) {
            return [0 => 'Senin', 1 => 'Selasa', 2 => 'Rabu', 3 => 'Kamis', 4 => 'Jumat', 5 => 'Sabtu', 6 => 'Minggu'];
        }

        $labels = [];

        for ($index = 0; $index < $cycleDays; $index++) {
            $labels[$index] = 'Hari ke-' . ($index + 1);
        }

        return $labels;
    }

    /**
     * Menjelaskan panjang siklus untuk tampilan daftar.
     *
     * @param int $cycleDays panjang siklus
     *
     * @return string "Mingguan" atau "Rotasi N hari"
     */
    public static function describe(int $cycleDays): string
    {
        return $cycleDays === self::WEEKLY_DAYS ? 'Mingguan' : 'Rotasi ' . $cycleDays . ' hari';
    }
}
