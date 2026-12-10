<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Menguji helper format tanggal, waktu, dan durasi (acceptance T-004).
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.4.
 *
 * @internal
 */
final class FormatHelperTest extends CIUnitTestCase
{
    /**
     * Memuat helper format sebelum setiap pengujian.
     */
    protected function setUp(): void
    {
        parent::setUp();
        helper('format');
    }

    /**
     * Memastikan tanggal database tampil dengan pola d-m-Y.
     */
    public function testFormatsDateFromDatabaseValue(): void
    {
        self::assertSame('06-12-2026', format_date('2026-12-06'));
        self::assertSame('06-12-2026', format_date('2026-12-06 14:05:09'));
    }

    /**
     * Memastikan tanggal kosong, tidak valid, atau tanggal palsu menjadi "-".
     */
    public function testReturnsDashForInvalidDate(): void
    {
        self::assertSame('-', format_date(null));
        self::assertSame('-', format_date(''));
        self::assertSame('-', format_date('bukan tanggal'));
        self::assertSame('-', format_date('2026-02-31'));
    }

    /**
     * Memastikan waktu tampil sebagai H:i.
     */
    public function testFormatsTime(): void
    {
        self::assertSame('14:05', format_time('2026-12-06 14:05:09'));
        self::assertSame('08:00', format_time('08:00:00'));
        self::assertSame('08:00', format_time('08:00'));
        self::assertSame('-', format_time(null));
        self::assertSame('-', format_time('25:00'));
    }

    /**
     * Memastikan durasi memakai pola H:MM dan jam tidak dibatasi 24.
     */
    public function testFormatsDurationInHoursAndMinutes(): void
    {
        self::assertSame('0:00', format_duration(0));
        self::assertSame('1:05', format_duration(65));
        self::assertSame('2:30', format_duration(150));
        self::assertSame('10:00', format_duration(600));
        self::assertSame('-1:05', format_duration(-65));
        self::assertSame('-', format_duration(null));
    }
}
