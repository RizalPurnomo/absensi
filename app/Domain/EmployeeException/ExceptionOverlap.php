<?php

declare(strict_types=1);

namespace App\Domain\EmployeeException;

/**
 * Penentu tumpang tindih exception approved dengan pengajuan baru.
 *
 * Layer: Domain. Dipakai bersama oleh pengajuan web (`EmployeeExceptionService`)
 * dan cuti ecuti (`ApiLeaveService`) agar aturan seharian versus parsial hanya
 * didefinisikan satu kali.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 5 dan docs/PRD.md FR-MD-5.
 */
final class ExceptionOverlap
{
    /**
     * Memeriksa apakah salah satu exception approved bertumpang tindih dengan pengajuan.
     *
     * Exception seharian selalu bertumpang tindih pada irisan tanggal; dua
     * pengajuan parsial hanya bertumpang tindih bila irisan jamnya berpotongan.
     *
     * @param list<array<string, mixed>> $rows    baris exception approved yang beririsan tanggal
     * @param array{start_time: string|null, end_time: string|null} $partial jam parsial pengajuan baru
     *
     * @return bool true bila ada tumpang tindih
     *
     * Contoh: seharian 2026-12-21 s.d. 23 versus parsial 2026-12-22 13:00–15:00 => true.
     */
    public static function exists(array $rows, array $partial): bool
    {
        foreach ($rows as $row) {
            $startDate   = (string) $row['start_date'];
            $endDate     = (string) $row['end_date'];
            $startTime   = is_string($row['start_time'] ?? null) ? $row['start_time'] : null;
            $endTime     = is_string($row['end_time'] ?? null) ? $row['end_time'] : null;
            $isFullDay   = $startDate !== $endDate || $startTime === null || $endTime === null;

            if ($isFullDay || $partial['start_time'] === null || $partial['end_time'] === null) {
                return true;
            }

            $existingStart = self::toMinutes($startTime);
            $existingEnd   = self::toMinutes($endTime);
            $newStart      = self::toMinutes($partial['start_time']);
            $newEnd        = self::toMinutes($partial['end_time']);

            if ($newStart < $existingEnd && $newEnd > $existingStart) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mengubah jam `H:i` atau `H:i:s` menjadi jumlah menit sejak tengah malam.
     *
     * @param string $time jam dalam format `H:i` atau `H:i:s`
     *
     * @return int jumlah menit
     */
    private static function toMinutes(string $time): int
    {
        $parts = explode(':', $time);

        return (int) $parts[0] * 60 + (int) ($parts[1] ?? 0);
    }
}
