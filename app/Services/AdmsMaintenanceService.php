<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AdmsRepository;
use Config\Adms;
use DateTimeImmutable;

/**
 * Use-case pemeliharaan data ADMS yang berjalan berkala.
 *
 * Layer: Service. Menentukan batas retensi `adms_request_logs` dari konfigurasi
 * lalu meminta repository menghapus baris yang lebih tua. Command
 * `adms:prune` hanya memanggil service ini agar aturan retensi tidak tersebar.
 *
 * Aturan bisnis: docs/DATABASE.md (retensi 14 hari) dan
 * docs/ARCHITECTURE.md bagian 3.4.
 */
final class AdmsMaintenanceService
{
    /**
     * @param AdmsRepository $repository akses data log request ADMS
     * @param Adms           $config     konfigurasi retensi endpoint ADMS
     */
    public function __construct(
        private readonly AdmsRepository $repository,
        private readonly Adms $config,
    ) {
    }

    /**
     * Menghapus log request ADMS yang melewati batas retensi.
     *
     * Batas retensi `0` atau negatif mematikan pembersihan agar operator dapat
     * menyimpan log lebih lama saat menelusuri masalah mesin.
     *
     * @param DateTimeImmutable $now waktu acuan pembersihan (zona aplikasi)
     *
     * @return int jumlah baris `adms_request_logs` yang dihapus
     *
     * Contoh: retensi 14 hari dan now 2026-12-13 03:30 => baris sebelum
     * 2026-11-29 03:30 dihapus.
     */
    public function pruneRequestLogs(DateTimeImmutable $now): int
    {
        if ($this->config->requestLogRetentionDays <= 0) {
            return 0;
        }

        $threshold = $now->modify('-' . $this->config->requestLogRetentionDays . ' days');

        return $this->repository->deleteRequestLogsBefore($threshold);
    }
}
