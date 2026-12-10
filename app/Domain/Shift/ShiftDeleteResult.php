<?php

declare(strict_types=1);

namespace App\Domain\Shift;

/**
 * Hasil penghapusan shift kerja.
 *
 * Layer: Domain. Shift yang sudah dipakai jadwal, kehadiran, atau pola jadwal
 * tidak boleh dihapus agar foreign key dan histori tetap utuh; shift tersebut
 * hanya dapat dinonaktifkan.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-4 dan docs/TASKS.md T-012.
 */
enum ShiftDeleteResult
{
    /** Shift berhasil dihapus. */
    case Deleted;

    /** Shift tidak ditemukan. */
    case NotFound;

    /** Shift masih dipakai jadwal, kehadiran, atau pola jadwal. */
    case InUse;
}
