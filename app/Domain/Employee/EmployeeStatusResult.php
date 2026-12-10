<?php

declare(strict_types=1);

namespace App\Domain\Employee;

/**
 * Hasil perubahan status aktif pegawai.
 *
 * Layer: Domain. Status pegawai diubah lewat aksi nonaktifkan/aktifkan, bukan
 * penghapusan fisik, sesuai docs/PRD.md FR-MD-2.
 */
enum EmployeeStatusResult
{
    /** Status pegawai berhasil diubah. */
    case Updated;

    /** Pegawai tidak ditemukan. */
    case NotFound;
}
