<?php

declare(strict_types=1);

namespace App\Domain\EmployeeException;

/**
 * Hasil penghapusan pengajuan exception pegawai.
 *
 * Layer: Domain. Pengajuan adalah data transaksi, sehingga boleh dihapus;
 * penghapusan exception approved tetap memicu hitung ulang hari terdampak.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 5.
 */
enum EmployeeExceptionDeleteResult
{
    /** Pengajuan berhasil dihapus. */
    case Deleted;

    /** Pengajuan tidak ditemukan atau di luar wewenang supervisor. */
    case NotFound;
}
