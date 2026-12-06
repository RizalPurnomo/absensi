<?php

declare(strict_types=1);

namespace App\Libraries\Adms;

/**
 * Hasil parsing satu body ATTLOG: baris valid dan baris yang ditolak.
 *
 * Layer: Library (PHP murni). Baris rusak tidak pernah menggagalkan batch;
 * pemanggil cukup mencatat `rejectedLines` ke log aplikasi.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.4.
 */
final readonly class AttlogParseResult
{
    /**
     * Membuat hasil parsing ATTLOG.
     *
     * @param list<AttlogRecord> $records       baris valid yang siap disimpan
     * @param list<string>       $rejectedLines baris tidak valid untuk dicatat ke log
     */
    public function __construct(
        public array $records,
        public array $rejectedLines,
    ) {
    }
}
