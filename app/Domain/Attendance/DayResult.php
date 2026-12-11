<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Hasil kalkulasi satu hari yang siap dipetakan ke `attendance_daily`.
 *
 * Layer: Domain. Objek ini hanya membawa data; penulisan ke database dilakukan
 * `CalculationService` pada T-020.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 3-4.
 */
final readonly class DayResult
{
    /**
     * @param AttendanceStatus       $status           status akhir hari
     * @param DateTimeImmutable|null $firstIn          tap masuk pertama, bila ada
     * @param DateTimeImmutable|null $lastOut          tap pulang terakhir, bila ada
     * @param int                    $punchCount       jumlah tap setelah dedup
     * @param int                    $lateMinutes      menit terlambat
     * @param int                    $earlyLeaveMinutes menit pulang cepat
     * @param int                    $workMinutes      menit kerja efektif
     * @param int                    $overtimeMinutes  menit lembur yang dihitung
     * @param int|null               $exceptionTypeId  jenis exception, bila status EXCEPTION
     */
    public function __construct(
        public AttendanceStatus $status,
        public ?DateTimeImmutable $firstIn = null,
        public ?DateTimeImmutable $lastOut = null,
        public int $punchCount = 0,
        public int $lateMinutes = 0,
        public int $earlyLeaveMinutes = 0,
        public int $workMinutes = 0,
        public int $overtimeMinutes = 0,
        public ?int $exceptionTypeId = null,
    ) {
    }
}
