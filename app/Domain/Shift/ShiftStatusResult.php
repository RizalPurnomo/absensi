<?php

declare(strict_types=1);

namespace App\Domain\Shift;

/**
 * Hasil perubahan status aktif shift kerja.
 *
 * Layer: Domain. Shift yang tidak dipakai lagi dinonaktifkan, bukan dihapus,
 * sehingga jadwal dan hasil kehadiran lama tetap dapat dibaca.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-4 dan docs/TASKS.md T-012.
 */
enum ShiftStatusResult
{
    /** Status shift berhasil diubah. */
    case Updated;

    /** Shift tidak ditemukan. */
    case NotFound;

    /** Pengaktifan ditolak karena hari default bentrok dengan shift aktif lain. */
    case DefaultDayConflict;
}
