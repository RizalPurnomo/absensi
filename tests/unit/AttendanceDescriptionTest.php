<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Report\AttendanceDescription;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Menguji penurunan kolom Keterangan Attendance Report (acceptance T-024).
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 3 dan docs/UI_REPORTS.md bagian 7.4.
 *
 * @internal
 */
final class AttendanceDescriptionTest extends CIUnitTestCase
{
    /**
     * Memastikan keterlambatan dan pulang cepat muncul dari menit.
     */
    public function testDerivesLateAndEarlyDescriptions(): void
    {
        self::assertSame(
            'Terlambat 25 mnt',
            AttendanceDescription::derive('HADIR', 25, 0),
        );
        self::assertSame(
            'Pulang cepat 10 mnt',
            AttendanceDescription::derive('HADIR', 0, 10),
        );
        self::assertSame(
            'Terlambat 25 mnt; Pulang cepat 10 mnt',
            AttendanceDescription::derive('HADIR', 25, 10),
        );
    }

    /**
     * Memastikan status exception memakai nama jenis exception.
     */
    public function testExceptionUsesTypeName(): void
    {
        self::assertSame(
            'Sakit',
            AttendanceDescription::derive('EXCEPTION', 0, 0, 'Sakit'),
        );
    }

    /**
     * Memastikan status libur memakai nama hari libur.
     */
    public function testHolidayUsesHolidayName(): void
    {
        self::assertSame(
            'Hari Raya',
            AttendanceDescription::derive('LIBUR', 0, 0, null, 'Hari Raya'),
        );
    }

    /**
     * Memastikan baris tanpa keterangan menghasilkan string kosong.
     */
    public function testReturnsEmptyStringWhenNothingApplies(): void
    {
        self::assertSame('', AttendanceDescription::derive('ALPHA', 0, 0));
        self::assertSame('', AttendanceDescription::derive('EXCEPTION', 0, 0, null));
        self::assertSame('', AttendanceDescription::derive('LIBUR', 0, 0, null, null));
    }
}
