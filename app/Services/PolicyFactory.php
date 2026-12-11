<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Attendance\LateMode;
use App\Domain\Attendance\Policy;
use App\Repositories\SettingRepository;

/**
 * Membangun `Policy` dari nilai tabel `settings`.
 *
 * Layer: Service. Membaca pengaturan lewat repository lalu mengubah teks
 * menjadi enum/angka dengan nilai bawaan `Policy` bila kosong atau tidak sah.
 * Konversi murni tersedia lewat `fromValues()` agar dapat dites tanpa database.
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6.
 */
final class PolicyFactory
{
    /**
     * @param SettingRepository $settings akses nilai tabel `settings`
     */
    public function __construct(private readonly SettingRepository $settings)
    {
    }

    /**
     * Membuat kebijakan dari seluruh nilai `settings` saat ini.
     *
     * @return Policy kebijakan kalkulasi yang siap disuntikkan ke domain
     */
    public function create(): Policy
    {
        return self::fromValues($this->settings->all());
    }

    /**
     * Mengubah peta nilai pengaturan menjadi `Policy`.
     *
     * Nilai yang kosong, bukan angka, negatif, atau tidak dikenal akan memakai
     * nilai bawaan `Policy` agar kesalahan konfigurasi tidak menggagalkan
     * kalkulasi.
     *
     * @param array<string, string|int|float|bool|null> $values peta `setting_key` ke nilai
     *
     * @return Policy kebijakan hasil konversi
     *
     * Contoh: `['late_mode' => 'excess_only', 'punch_dedupe_minutes' => '10']`
     * menghasilkan mode `excess_only` dan dedup 10 menit; kunci lain memakai default.
     */
    public static function fromValues(array $values): Policy
    {
        $defaults = new Policy();

        return new Policy(
            lateMode: self::lateMode($values['late_mode'] ?? null, $defaults->lateMode),
            alphaGraceMinutes: self::nonNegativeInt(
                $values['alpha_grace_minutes'] ?? null,
                $defaults->alphaGraceMinutes,
            ),
            punchDedupeMinutes: self::nonNegativeInt(
                $values['punch_dedupe_minutes'] ?? null,
                $defaults->punchDedupeMinutes,
            ),
            singlePunchAsAbsent: self::boolValue(
                $values['single_punch_as_absent'] ?? null,
                $defaults->singlePunchAsAbsent,
            ),
            offDayOvertimeMinMinutes: self::nonNegativeInt(
                $values['offday_overtime_min_min'] ?? null,
                $defaults->offDayOvertimeMinMinutes,
            ),
            offDayOvertimeStepMinutes: self::nonNegativeInt(
                $values['offday_overtime_step_min'] ?? null,
                $defaults->offDayOvertimeStepMinutes,
            ),
        );
    }

    /**
     * Mengubah teks mode terlambat menjadi enum.
     *
     * @param mixed    $value    nilai mentah dari settings
     * @param LateMode $fallback nilai yang dipakai bila tidak dikenal
     *
     * @return LateMode mode terlambat yang sah
     */
    private static function lateMode(mixed $value, LateMode $fallback): LateMode
    {
        if (! is_string($value)) {
            return $fallback;
        }

        return LateMode::tryFrom(strtolower(trim($value))) ?? $fallback;
    }

    /**
     * Mengubah nilai menjadi bilangan bulat tidak negatif.
     *
     * @param mixed $value    nilai mentah dari settings
     * @param int   $fallback nilai yang dipakai bila tidak sah
     *
     * @return int bilangan bulat >= 0
     */
    private static function nonNegativeInt(mixed $value, int $fallback): int
    {
        if (! is_numeric($value)) {
            return $fallback;
        }

        $number = (int) $value;

        return $number >= 0 ? $number : $fallback;
    }

    /**
     * Mengubah nilai menjadi boolean dengan mengenali teks umum.
     *
     * @param mixed $value    nilai mentah dari settings
     * @param bool  $fallback nilai yang dipakai bila tidak dikenal
     *
     * @return bool hasil konversi
     */
    private static function boolValue(mixed $value, bool $fallback): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }

        if (! is_string($value)) {
            return $fallback;
        }

        return match (strtolower(trim($value))) {
            '1', 'true', 'on', 'yes'  => true,
            '0', 'false', 'off', 'no' => false,
            default                   => $fallback,
        };
    }
}
