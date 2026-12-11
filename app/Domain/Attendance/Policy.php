<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

/**
 * Kebijakan global yang memengaruhi kalkulasi kehadiran.
 *
 * Layer: Domain. Nilai dibangun dari tabel `settings` oleh `PolicyFactory`.
 * Nilai bawaan pada konstruktor sama dengan PRD bagian 2.6 sehingga objek
 * tetap dapat dipakai tanpa database.
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6 dan docs/BUSINESS_RULES.md bagian 3-4.
 */
final readonly class Policy
{
    /**
     * @param LateMode $lateMode                  cara menghitung keterlambatan
     * @param int      $alphaGraceMinutes         menit tenggang setelah jam pulang sebelum ALPHA
     * @param int      $punchDedupeMinutes        jarak minimum antar tap agar tidak dianggap duplikat
     * @param bool     $singlePunchAsAbsent        true bila satu tap langsung dianggap ALPHA
     * @param int      $offDayOvertimeMinMinutes  menit minimum lembur hari libur/off
     * @param int      $offDayOvertimeStepMinutes kelipatan pembulatan lembur hari libur/off
     */
    public function __construct(
        public LateMode $lateMode = LateMode::FromStart,
        public int $alphaGraceMinutes = 120,
        public int $punchDedupeMinutes = 5,
        public bool $singlePunchAsAbsent = false,
        public int $offDayOvertimeMinMinutes = 30,
        public int $offDayOvertimeStepMinutes = 30,
    ) {
    }
}
