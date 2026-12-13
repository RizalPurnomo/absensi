<?php

declare(strict_types=1);

namespace App\Domain\Device;

use DateTimeImmutable;

/**
 * Menentukan status online mesin absensi dari waktu terakhir terlihat.
 *
 * Layer: Domain (PHP murni). Mesin dianggap online bila `last_seen_at` berada
 * dalam lima menit terakhir; nilai kosong atau tidak valid dianggap offline.
 *
 * Aturan bisnis: docs/PRD.md FR-DEV-3 dan docs/UI_REPORTS.md §7.3.
 */
final class DevicePresence
{
    /** Jendela waktu online dalam menit. */
    public const ONLINE_WINDOW_MINUTES = 5;

    /** Format waktu database yang diterima. */
    private const DATETIME_FORMAT = '!Y-m-d H:i:s';

    /** Format keluaran untuk memastikan waktu diurai secara ketat. */
    private const DATETIME_OUTPUT_FORMAT = 'Y-m-d H:i:s';

    /**
     * Memeriksa apakah mesin masih dianggap online.
     *
     * @param string|null       $lastSeenAt waktu terakhir mesin menghubungi server
     * @param DateTimeImmutable $now        waktu acuan pemeriksaan
     *
     * @return bool true bila selisihnya tidak lebih dari lima menit
     *
     * Contoh: last_seen_at 5 menit lalu => true; 5 menit 1 detik lalu => false.
     */
    public function isOnline(?string $lastSeenAt, DateTimeImmutable $now): bool
    {
        $lastSeen = $this->parse($lastSeenAt);

        if (! $lastSeen instanceof DateTimeImmutable) {
            return false;
        }

        return $lastSeen->getTimestamp() >= $now->modify('-' . self::ONLINE_WINDOW_MINUTES . ' minutes')->getTimestamp();
    }

    /**
     * Menentukan batas waktu paling awal agar mesin dianggap online.
     *
     * Dipakai query agregat dashboard agar ambang lima menit hanya didefinisikan
     * di satu tempat bersama `isOnline()`.
     *
     * @param DateTimeImmutable $now waktu acuan pemeriksaan
     *
     * @return DateTimeImmutable waktu `now` dikurangi jendela online
     *
     * Contoh: now 12:00:00 => 11:55:00.
     */
    public function onlineSince(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify('-' . self::ONLINE_WINDOW_MINUTES . ' minutes');
    }

    /**
     * Mengurai waktu database secara ketat.
     *
     * @param string|null $value nilai kolom `devices.last_seen_at`
     *
     * @return DateTimeImmutable|null waktu valid, atau null bila kosong/tidak valid
     */
    private function parse(?string $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat(self::DATETIME_FORMAT, $value);

        if (! $date instanceof DateTimeImmutable) {
            return null;
        }

        return $date->format(self::DATETIME_OUTPUT_FORMAT) === $value ? $date : null;
    }
}
