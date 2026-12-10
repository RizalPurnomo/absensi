<?php

declare(strict_types=1);

namespace App\Domain\Holiday;

/**
 * Hasil penghapusan hari libur.
 *
 * Layer: Domain. Hari libur tidak memiliki kolom status, sehingga koreksi
 * data dilakukan dengan menghapus baris lalu menghitung ulang tanggalnya.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-3 dan docs/TASKS.md T-011.
 */
enum HolidayDeleteResult
{
    /** Hari libur berhasil dihapus. */
    case Deleted;

    /** Hari libur tidak ditemukan. */
    case NotFound;
}
