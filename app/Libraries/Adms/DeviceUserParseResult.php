<?php

declare(strict_types=1);

namespace App\Libraries\Adms;

/**
 * Hasil parsing satu body USERINFO: baris valid dan baris yang ditolak.
 *
 * Layer: Library (PHP murni). Baris rusak tidak pernah menggagalkan batch.
 * Baris ditolak tidak memuat password sehingga aman dicatat sebagai jumlah,
 * bukan isi, ke log aplikasi.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.4.
 */
final readonly class DeviceUserParseResult
{
    /**
     * Membuat hasil parsing USERINFO.
     *
     * @param list<DeviceUserRecord> $records       baris valid yang siap disimpan
     * @param list<string>           $rejectedLines baris tidak valid untuk dihitung
     */
    public function __construct(
        public array $records,
        public array $rejectedLines,
    ) {
    }
}
