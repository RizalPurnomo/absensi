<?php

declare(strict_types=1);

namespace App\Domain\Holiday;

/**
 * Jenis hari libur pada tabel `holidays`.
 *
 * Layer: Domain (PHP murni, tanpa dependensi CI4). Jenis menentukan label
 * tampilan; perhitungan kehadiran hanya membedakan ada/tidaknya libur.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-3.
 */
enum HolidayType: string
{
    /** Hari libur nasional. */
    case National = 'national';

    /** Cuti bersama yang ditetapkan pemerintah. */
    case JointLeave = 'joint_leave';

    /** Hari libur khusus perusahaan. */
    case Company = 'company';

    /**
     * Mengambil label jenis untuk tampilan bahasa Indonesia.
     *
     * @return string label singkat, misalnya `Nasional`
     */
    public function label(): string
    {
        return match ($this) {
            self::National   => 'Nasional',
            self::JointLeave => 'Cuti Bersama',
            self::Company    => 'Perusahaan',
        };
    }

    /**
     * Mengambil seluruh nilai enum untuk aturan validasi dan pilihan form.
     *
     * @return list<string> nilai enum terurut sesuai deklarasi
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $type): string => $type->value,
            self::cases(),
        );
    }
}
