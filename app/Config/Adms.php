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
}
