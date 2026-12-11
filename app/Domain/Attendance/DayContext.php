<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Seluruh masukan yang dibutuhkan untuk menghitung satu hari satu pegawai.
 *
 * Layer: Domain. Konteks dirakit oleh `DayContextBuilder` (Service) dari
 * database; `AttendanceCalculator` tidak pernah membaca database sendiri.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 3-5.
 */
final readonly class DayContext
{
    /**
     * @param DateTimeImmutable       $workDate               tanggal kerja (jam 00:00:00)
     * @param ShiftSpec|null          $shift                  shift terjadwal; null berarti hari off
     * @param bool                    $isHoliday              true bila tanggal merah berlaku dan jadwal tidak bertanda override
     * @param int|null                $fullDayExceptionTypeId jenis exception seharian yang disetujui, bila ada
     * @param list<DateTimeImmutable> $punches                tap terurut, di dalam window, sudah di-dedup oleh PunchResolver
     * @param DateTimeImmutable|null  $effectiveStart         jam masuk efektif akibat exception parsial; null memakai jadwal shift
     * @param DateTimeImmutable|null  $effectiveEnd           jam pulang efektif akibat exception parsial; null memakai jadwal shift
     */
    public function __construct(
        public DateTimeImmutable $workDate,
        public ?ShiftSpec $shift,
        public bool $isHoliday,
        public ?int $fullDayExceptionTypeId,
        public array $punches,
        public ?DateTimeImmutable $effectiveStart = null,
        public ?DateTimeImmutable $effectiveEnd = null,
    ) {
    }
}
