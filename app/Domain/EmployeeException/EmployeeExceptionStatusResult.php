<?php

declare(strict_types=1);

namespace App\Domain\EmployeeException;

/**
 * Hasil approval atau penolakan pengajuan exception.
 *
 * Layer: Domain. Status `Overlap` dipakai saat approver mencoba menyetujui
 * pengajuan yang bertumpang tindih dengan exception approved lain.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5.
 */
enum EmployeeExceptionStatusResult
{
    /** Status pengajuan berhasil diubah. */
    case Updated;

    /** Pengajuan tidak ditemukan atau di luar wewenang supervisor. */
    case NotFound;

    /** Pengajuan bertumpang tindih dengan exception approved lain. */
    case Overlap;
}
