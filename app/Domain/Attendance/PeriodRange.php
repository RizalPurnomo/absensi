<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Rentang tanggal periode kalkulasi dan penguncian payroll.
 *
 * Layer: Domain. Rentang selalu tervalidasi: tanggal harus nyata, awal tidak
 * melewati akhir, dan panjangnya dibatasi agar enqueue manual maupun penguncian
 * tidak membentang terlalu jauh dalam satu aksi.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §5 dan docs/UI_REPORTS.md §7.3.
 */
final readonly class PeriodRange
{
    /** Panjang periode maksimum dalam hari (inklusif). */
    public const MAX_DAYS = 31;

    /** Format tanggal yang dipakai aplikasi dan database. */
    private const DATE_FORMAT = 'Y-m-d';

    /** Format masukan ketat agar tanggal palsu seperti 2026-02-31 ditolak. */
    private const INPUT_FORMAT = '!Y-m-d';

    /**
     * @param DateTimeImmutable $start tanggal awal pada tengah malam
     * @param DateTimeImmutable $end   tanggal akhir pada tengah malam
     */
    private function __construct(
        private DateTimeImmutable $start,
        private DateTimeImmutable $end,
    ) {
    }

    /**
     * Membentuk rentang dari dua string tanggal.
     *
     * @param string|null $start tanggal awal `Y-m-d`
     * @param string|null $end   tanggal akhir `Y-m-d`
     *
     * @return self|null rentang valid, atau null bila tanggal tidak sah/terlalu panjang
     *
     * Contoh: fromStrings('2026-12-01', '2026-12-31') => rentang 31 hari.
     */
    public static function fromStrings(?string $start, ?string $end): ?self
    {
        $startDate = self::parse($start);
        $endDate   = self::parse($end);

        if ($startDate === null || $endDate === null || $startDate > $endDate) {
            return null;
        }

        $range = new self($startDate, $endDate);

        return $range->days() > self::MAX_DAYS ? null : $range;
    }

    /**
     * Membentuk rentang satu bulan penuh dari tanggal mana pun di bulan itu.
     *
     * Selalu menghasilkan rentang maksimum 31 hari sehingga aman dipakai
     * sebagai nilai bawaan halaman Calculate.
     *
     * @param DateTimeImmutable $day tanggal acuan di bulan yang dipilih
     *
     * @return self rentang dari tanggal 1 sampai akhir bulan
     *
     * Contoh: forMonth(2026-02-15) => 2026-02-01 sampai 2026-02-28.
     */
    public static function forMonth(DateTimeImmutable $day): self
    {
        return new self(
            $day->modify('first day of this month')->setTime(0, 0, 0),
            $day->modify('last day of this month')->setTime(0, 0, 0),
        );
    }

    /**
     * Mengambil tanggal awal dalam format database.
     *
     * @return string tanggal `Y-m-d`
     */
    public function start(): string
    {
        return $this->start->format(self::DATE_FORMAT);
    }

    /**
     * Mengambil tanggal akhir dalam format database.
     *
     * @return string tanggal `Y-m-d`
     */
    public function end(): string
    {
        return $this->end->format(self::DATE_FORMAT);
    }

    /**
     * Menghitung jumlah hari pada rentang ini secara inklusif.
     *
     * @return int jumlah hari, misalnya 31 untuk 2026-12-01 sampai 2026-12-31
     */
    public function days(): int
    {
        return (int) $this->start->diff($this->end)->days + 1;
    }

    /**
     * Menyusun daftar tanggal dari awal sampai akhir.
     *
     * @return list<string> tanggal `Y-m-d` terurut naik
     *
     * Contoh: rentang 2026-12-01 sampai 2026-12-03 => tiga tanggal.
     */
    public function dates(): array
    {
        $dates  = [];
        $cursor = $this->start;

        while ($cursor <= $this->end) {
            $dates[] = $cursor->format(self::DATE_FORMAT);
            $cursor  = $cursor->modify('+1 day');
        }

        return $dates;
    }

    /**
     * Mengurai satu tanggal secara ketat.
     *
     * @param string|null $value tanggal `Y-m-d`
     *
     * @return DateTimeImmutable|null tanggal pada tengah malam, atau null bila tidak valid
     */
    private static function parse(?string $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        $text = trim($value);
        $date = DateTimeImmutable::createFromFormat(self::INPUT_FORMAT, $text);

        if (! $date instanceof DateTimeImmutable || $date->format(self::DATE_FORMAT) !== $text) {
            return null;
        }

        return $date;
    }
}
