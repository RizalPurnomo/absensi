<?php

declare(strict_types=1);

namespace App\Domain\ExceptionType;

/**
 * Hasil penghapusan master jenis exception.
 *
 * Layer: Domain. Jenis yang sudah dipakai pengajuan atau hasil kehadiran tidak
 * boleh dihapus agar foreign key dan histori tetap utuh.
 *
 * Aturan bisnis: docs/DATABASE.md (jenis exception yang dipakai hanya boleh
 * dinonaktifkan) dan docs/TASKS.md T-013.
 */
enum ExceptionTypeDeleteResult
{
    /** Jenis exception berhasil dihapus. */
    case Deleted;

    /** Jenis exception tidak ditemukan. */
    case NotFound;

    /** Jenis exception masih dipakai data lain. */
    case InUse;
}
