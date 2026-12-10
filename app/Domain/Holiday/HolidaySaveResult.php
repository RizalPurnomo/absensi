<?php

declare(strict_types=1);

namespace App\Domain\Holiday;

/**
 * Hasil penyimpanan hari libur.
 *
 * Layer: Domain. Service mengembalikan nilai ini agar controller dapat memilih
 * pesan kesalahan tanpa mengetahui aturan keunikan tanggal per lingkup.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-3 dan docs/TASKS.md T-011.
 */
enum HolidaySaveResult
{
    /** Hari libur berhasil dibuat atau diperbarui. */
    case Saved;

    /** Hari libur yang akan diubah tidak ditemukan. */
    case NotFound;

    /** Tanggal dan lingkup yang sama sudah dipakai hari libur lain. */
    case DuplicateScope;

    /** Departemen yang dipilih tidak ada. */
    case InvalidDepartment;

    /** Jenis hari libur tidak dikenal. */
    case InvalidType;

    /** Tanggal tidak memakai format `Y-m-d` yang sah. */
    case InvalidDate;

    /** Nama kosong atau melebihi batas kolom. */
    case InvalidData;
}
