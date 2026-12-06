<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Cache\CacheInterface;

/**
 * Membatasi jumlah percobaan login gagal per identitas (username + IP).
 *
 * Memakai cache sebagai penyimpanan hitungan dengan jendela waktu tetap:
 * maksimum 5 kegagalan dalam 15 menit. Setelah batas tercapai, percobaan
 * berikutnya ditolak sampai hitungan kedaluwarsa. Memakai cache (bukan tabel
 * baru) agar tidak menambah skema database untuk data sementara.
 *
 * Aturan bisnis: docs/TASKS.md T-003 (5 kali / 15 menit).
 */
final class LoginAttemptLimiter
{
    /**
     * Jumlah maksimum percobaan gagal dalam satu jendela waktu.
     */
    public const MAX_ATTEMPTS = 5;

    /**
     * Panjang jendela waktu dalam detik (15 menit).
     */
    public const WINDOW_SECONDS = 900;

    /**
     * @param CacheInterface $cache penyimpanan hitungan percobaan
     */
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    /**
     * Memeriksa apakah identitas sudah melewati batas percobaan.
     *
     * @param string $identity kunci identitas, biasanya "username|ip"
     *
     * @return bool true bila percobaan berikutnya harus ditolak
     */
    public function isLimited(string $identity): bool
    {
        return $this->currentCount($identity) >= self::MAX_ATTEMPTS;
    }

    /**
     * Mencatat satu percobaan login yang gagal.
     *
     * TTL diperbarui pada setiap kegagalan sehingga jendela bergeser mengikuti
     * percobaan terakhir.
     *
     * @param string $identity kunci identitas, biasanya "username|ip"
     */
    public function recordFailure(string $identity): void
    {
        $this->cache->save($this->cacheKey($identity), $this->currentCount($identity) + 1, self::WINDOW_SECONDS);
    }

    /**
     * Menghapus hitungan percobaan setelah login berhasil.
     *
     * @param string $identity kunci identitas, biasanya "username|ip"
     */
    public function clear(string $identity): void
    {
        $this->cache->delete($this->cacheKey($identity));
    }

    /**
     * Mengambil jumlah kegagalan yang tercatat saat ini.
     *
     * @param string $identity kunci identitas
     *
     * @return int jumlah kegagalan (0 bila belum ada)
     */
    private function currentCount(string $identity): int
    {
        return (int) ($this->cache->get($this->cacheKey($identity)) ?? 0);
    }

    /**
     * Menyusun nama kunci cache yang stabil untuk satu identitas.
     *
     * @param string $identity kunci identitas
     *
     * @return string nama kunci cache
     */
    private function cacheKey(string $identity): string
    {
        return 'login_attempts_' . hash('sha256', $identity);
    }
}
