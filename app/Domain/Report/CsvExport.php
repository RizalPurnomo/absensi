<?php

declare(strict_types=1);

namespace App\Domain\Report;

/**
 * Deskripsi satu berkas CSV laporan: nama berkas, header, dan baris data.
 *
 * Layer: Domain. Objek ini hanya membawa data yang sudah disiapkan service
 * menuju lapisan HTTP; baris sengaja berupa `iterable` agar sumbernya dapat
 * generator (di-stream) dan tidak perlu memuat seluruh hasil ke memori.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.4 (Export CSV).
 */
final readonly class CsvExport
{
    /**
     * @param string                     $filename nama berkas unduhan, mis. `raw-data-2026-12-11.csv`
     * @param list<string>               $headers  teks baris pertama CSV
     * @param iterable<int, list<string>> $rows     baris data siap tulis, satu baris satu list sel
     */
    public function __construct(
        public string $filename,
        public array $headers,
        public iterable $rows,
    ) {
    }
}
