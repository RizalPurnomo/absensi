<?php

declare(strict_types=1);

/**
 * Helper format tanggal, waktu, dan durasi untuk tampilan laporan.
 *
 * Semua fungsi menerima nilai dari database dan mengembalikan string siap
 * tampil. Nilai kosong atau tidak valid dikembalikan sebagai tanda "-" agar
 * tabel tidak menampilkan tanggal palsu.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.4 (format laporan).
 */

if (! function_exists('format_date')) {
    /**
     * Memformat tanggal menjadi tampilan laporan.
     *
     * Menerima format database `Y-m-d`, `Y-m-d H:i`, atau `Y-m-d H:i:s`.
     *
     * @param string|null $value  nilai tanggal dari database
     * @param string      $format format keluaran sesuai `DateTimeImmutable::format()`
     *
     * @return string tanggal terformat, atau "-" bila nilai kosong/tidak valid
     *
     * Contoh: format_date('2026-12-06') => "06-12-2026".
     */
    function format_date(?string $value, string $format = 'd-m-Y'): string
    {
        $date = format_parse_datetime($value);

        return $date instanceof DateTimeImmutable ? $date->format($format) : '-';
    }
}

if (! function_exists('format_time')) {
    /**
     * Memformat waktu menjadi tampilan jam dan menit.
     *
     * Menerima format tanggal-waktu seperti `format_date()`, serta nilai
     * `TIME` MySQL (`H:i:s` atau `H:i`) yang dipakai tabel shift.
     *
     * @param string|null $value  nilai waktu dari database
     * @param string      $format format keluaran sesuai `DateTimeImmutable::format()`
     *
     * @return string waktu terformat, atau "-" bila nilai kosong/tidak valid
     *
     * Contoh: format_time('2026-12-06 14:05:09') => "14:05";
     * format_time('08:00:00') => "08:00".
     */
    function format_time(?string $value, string $format = 'H:i'): string
    {
        $date = format_parse_datetime($value) ?? format_parse_clock($value);

        return $date instanceof DateTimeImmutable ? $date->format($format) : '-';
    }
}

if (! function_exists('format_parse_clock')) {
    /**
     * Mengurai nilai jam saja (`H:i:s` atau `H:i`) secara ketat.
     *
     * Dipakai `format_time()` untuk kolom `TIME` MySQL sehingga nilai seperti
     * `25:00` atau `08:60` tidak ditampilkan sebagai jam lain.
     *
     * @param string|null $value nilai jam dari database
     *
     * @return DateTimeImmutable|null objek waktu pada tanggal acuan, atau null bila tidak valid
     */
    function format_parse_clock(?string $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $formats = ['!H:i:s', '!H:i'];

        foreach ($formats as $format) {
            $time = DateTimeImmutable::createFromFormat($format, $value);

            if ($time instanceof DateTimeImmutable && $time->format(substr($format, 1)) === $value) {
                return $time;
            }
        }

        return null;
    }
}

if (! function_exists('format_duration')) {
    /**
     * Memformat durasi menit menjadi jam dan menit.
     *
     * Hasil memakai pola `H:MM`; jam tidak dibatasi 24 sehingga durasi 150
     * menit tampil sebagai "2:30". Nilai negatif tetap mempertahankan tanda.
     *
     * @param int|null $minutes durasi dalam menit
     *
     * @return string durasi terformat, atau "-" bila nilainya null
     *
     * Contoh: format_duration(65) => "1:05"; format_duration(-65) => "-1:05".
     */
    function format_duration(?int $minutes): string
    {
        if ($minutes === null) {
            return '-';
        }

        $isNegative = $minutes < 0;
        $absolute   = abs($minutes);

        return sprintf(
            '%s%d:%02d',
            $isNegative ? '-' : '',
            intdiv($absolute, 60),
            $absolute % 60,
        );
    }
}

if (! function_exists('format_parse_datetime')) {
    /**
     * Mengurai nilai tanggal database secara ketat.
     *
     * `DateTimeImmutable::createFromFormat()` menerima tanggal yang tidak ada
     * (misalnya 2026-02-31) dengan menormalkannya. Perbandingan hasil format
     * dengan input asli mencegah tanggal tidak valid dianggap sah.
     *
     * @param string|null $value nilai tanggal dari database
     *
     * @return DateTimeImmutable|null objek tanggal, atau null bila tidak valid
     */
    function format_parse_datetime(?string $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $formats = ['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d'];

        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);

            if ($date instanceof DateTimeImmutable && $date->format(substr($format, 1)) === $value) {
                return $date;
            }
        }

        return null;
    }
}
