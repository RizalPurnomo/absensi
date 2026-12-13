<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Konfigurasi endpoint ADMS.
 *
 * Nilai dapat ditimpa lewat `.env`, misalnya `adms.allowedIps = '10.0.0.5'`
 * dan `adms.rateLimitPerMinute = 120`.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.6.
 */
final class Adms extends BaseConfig
{
    /**
     * Daftar alamat IP mesin yang boleh mengakses `/iclock/*`, dipisah koma.
     *
     * String kosong berarti pembatasan IP tidak aktif (misalnya pada
     * pengembangan lokal); produksi wajib mengisinya.
     */
    public string $allowedIps = '';

    /** Jumlah maksimum request per menit untuk setiap serial number. */
    public int $rateLimitPerMinute = 120;

    /**
     * Retensi `adms_request_logs` dalam hari sebelum dihapus `adms:prune`.
     *
     * Nilai 0 atau negatif mematikan pembersihan otomatis. Default 14 hari
     * mengikuti docs/DATABASE.md dan docs/ARCHITECTURE.md bagian 3.4.
     */
    public int $requestLogRetentionDays = 14;
}
