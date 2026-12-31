<?php

declare(strict_types=1);

namespace App\Domain\EmployeeException;

use DateTimeImmutable;

/**
 * Penyusun pasangan pegawai-tanggal terdampak oleh perubahan exception.
 *
 * Layer: Domain. Dipakai oleh pengajuan web dan cuti ecuti agar enqueue ulang
 * mencakup seluruh hari inklusif pada rentang tanggal yang berubah.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 5 (pemicu hitung ulang).
 */
final class AffectedDates
{
    /** Format masukan tanggal yang ketat. */
    private const DATE_INPUT_FORMAT = '!Y-m-d';

    /** Format keluaran tanggal. */
    private const DATE_OUTPUT_FORMAT = 'Y-m-d';

    /**
     * Menyusun pasangan pegawai-tanggal untuk seluruh rentang inklusif.
     *
     * @param int    $employeeId ID pegawai
     * @param string $startDate  tanggal mulai `Y-m-d`
     * @param string $endDate    tanggal selesai `Y-m-d`
     *
     * @return list<array{employee_id: int, work_date: string}> pasangan unik
     *
     * Contoh: pegawai 5, 2026-12-21 s.d. 2026-12-23 => tiga pasangan berturut-turut.
     */
    public static function pairs(int $employeeId, string $startDate, string $endDate): array
    {
        $cursor = DateTimeImmutable::createFromFormat(self::DATE_INPUT_FORMAT, $startDate);
        $stop   = DateTimeImmutable::createFromFormat(self::DATE_INPUT_FORMAT, $endDate);

        if (
            ! $cursor instanceof DateTimeImmutable
            || ! $stop instanceof DateTimeImmutable
            || $cursor->format(self::DATE_OUTPUT_FORMAT) !== $startDate
            || $stop->format(self::DATE_OUTPUT_FORMAT) !== $endDate
        ) {
            return [];
        }

        $pairs = [];

        while ($cursor <= $stop) {
            $pairs[] = [
                'employee_id' => $employeeId,
                'work_date'   => $cursor->format(self::DATE_OUTPUT_FORMAT),
            ];
            $cursor = $cursor->modify('+1 day');
        }

        return $pairs;
    }
}
