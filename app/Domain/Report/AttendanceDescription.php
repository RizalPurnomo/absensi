<?php

declare(strict_types=1);

namespace App\Domain\Report;

use App\Domain\Attendance\AttendanceStatus;

/**
 * Menurunkan teks kolom Keterangan pada Attendance Report dari satu baris
 * kehadiran.
 *
 * Layer: Domain. Teks tidak disimpan di database karena seluruhnya dapat
 * diturunkan dari status, menit terlambat/pulang cepat, jenis exception, dan
 * nama hari libur. Dengan begitu laporan tetap konsisten saat angka atau nama
 * master berubah tanpa migrasi data.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 3 dan docs/UI_REPORTS.md bagian 7.4.
 */
final class AttendanceDescription
{
    /** Pola keterangan keterlambatan dalam menit. */
    private const LATE_TEMPLATE = 'Terlambat %d mnt';

    /** Pola keterangan pulang cepat dalam menit. */
    private const EARLY_TEMPLATE = 'Pulang cepat %d mnt';

    /** Pemisah bila satu baris terlambat sekaligus pulang cepat. */
    private const PART_SEPARATOR = '; ';

    /**
     * Menyusun keterangan tampilan untuk satu baris kehadiran.
     *
     * Status `EXCEPTION` memakai nama jenis exception dan status `LIBUR`
     * memakai nama hari libur karena keduanya menjelaskan alasan hari tersebut.
     * Selain itu keterangan dibentuk dari menit terlambat dan pulang cepat;
     * bila keduanya terjadi, kedua keterangan digabung dengan `; `.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 3 (terlambat/pulang cepat bukan status).
     *
     * @param string      $status            nilai `attendance_daily.status`
     * @param int         $lateMinutes       menit terlambat
     * @param int         $earlyLeaveMinutes menit pulang cepat
     * @param string|null $exceptionName     nama jenis exception, bila ada
     * @param string|null $holidayName       nama hari libur yang berlaku, bila ada
     *
     * @return string keterangan siap tampil, atau string kosong bila tidak ada
     *
     * Contoh: status HADIR, terlambat 25, pulang cepat 0 => "Terlambat 25 mnt";
     * status EXCEPTION dengan nama "Sakit" => "Sakit".
     */
    public static function derive(
        string $status,
        int $lateMinutes,
        int $earlyLeaveMinutes,
        ?string $exceptionName = null,
        ?string $holidayName = null,
    ): string {
        if ($status === AttendanceStatus::Exception->value) {
            return trim((string) $exceptionName);
        }

        if ($status === AttendanceStatus::Holiday->value) {
            return trim((string) $holidayName);
        }

        $parts = [];

        if ($lateMinutes > 0) {
            $parts[] = sprintf(self::LATE_TEMPLATE, $lateMinutes);
        }

        if ($earlyLeaveMinutes > 0) {
            $parts[] = sprintf(self::EARLY_TEMPLATE, $earlyLeaveMinutes);
        }

        return implode(self::PART_SEPARATOR, $parts);
    }
}
