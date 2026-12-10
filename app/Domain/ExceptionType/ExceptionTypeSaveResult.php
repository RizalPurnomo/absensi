<?php

declare(strict_types=1);

namespace App\Domain\ExceptionType;

/**
 * Hasil penyimpanan master jenis exception.
 *
 * Layer: Domain. Service mengembalikan nilai ini agar controller dapat memilih
 * pesan kesalahan tanpa mengetahui aturan keunikan kode dan batas kolom.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5 dan docs/TASKS.md T-013.
 */
enum ExceptionTypeSaveResult
{
    /** Jenis exception berhasil dibuat atau diperbarui. */
    case Saved;

    /** Jenis exception yang akan diubah tidak ditemukan. */
    case NotFound;

    /** Kode jenis exception sudah dipakai baris lain. */
    case DuplicateCode;

    /** Kode kosong, terlalu panjang, atau memuat karakter terlarang. */
    case InvalidCode;

    /** Nama kosong atau melebihi batas kolom. */
    case InvalidName;
}
