<?php

declare(strict_types=1);

namespace App\Domain\ExceptionType;

/**
 * Hasil perubahan status aktif master jenis exception.
 *
 * Layer: Domain. Controller memakai nilai ini untuk membedakan 404 dan respons
 * berhasil tanpa mengakses repository.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5.
 */
enum ExceptionTypeStatusResult
{
    /** Status aktif berhasil diubah. */
    case Updated;

    /** Jenis exception tidak ditemukan. */
    case NotFound;
}
