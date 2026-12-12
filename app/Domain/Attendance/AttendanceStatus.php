<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

/**
 * Status akhir satu hari kerja; nilainya disimpan di `attendance_daily.status`.
 *
 * Layer: Domain. Terlambat dan pulang cepat bukan status, melainkan angka
 * menit pada baris `HADIR` (BUSINESS_RULES bagian 3).
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 3.
 */
enum AttendanceStatus: string
{
    /** Hadir dengan tap masuk dan pulang yang sah. */
    case Present = 'HADIR';

    /** Tidak hadir tanpa keterangan. */
    case Absent = 'ALPHA';

    /** Hanya satu tap; perlu dikoreksi HR. */
    case Incomplete = 'INCOMPLETE';

    /** Tanggal merah yang berlaku. */
    case Holiday = 'LIBUR';

    /** Tidak ada jadwal shift pada tanggal tersebut. */
    case DayOff = 'OFF';

    /** Sakit/izin/cuti/dinas seharian; jenisnya di `exception_type_id`. */
    case Exception = 'EXCEPTION';

    /** Belum melewati batas penetapan alpha. */
    case Pending = 'PENDING';

    /**
     * Mengambil label status untuk tampilan bahasa Indonesia.
     *
     * @return string label singkat, misalnya `Perlu Koreksi`
     */
    public function label(): string
    {
        return match ($this) {
            self::Present    => 'Hadir',
            self::Absent     => 'Alpha',
            self::Incomplete => 'Perlu Koreksi',
            self::Holiday    => 'Libur',
            self::DayOff     => 'Tanggal Off',
            self::Exception  => 'Exception',
            self::Pending    => 'Pending',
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
            static fn (self $status): string => $status->value,
            self::cases(),
        );
    }
}
