<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

/**
 * Hasil penghapusan pola jadwal.
 *
 * Layer: Domain. Controller hanya membedakan pola yang tidak ditemukan dari
 * penghapusan yang berhasil.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-2 dan docs/TASKS.md T-015.
 */
enum PatternDeleteResult
{
    /** Pola dan komposisi harinya berhasil dihapus. */
    case Deleted;

    /** Pola tidak ditemukan. */
    case NotFound;
}
