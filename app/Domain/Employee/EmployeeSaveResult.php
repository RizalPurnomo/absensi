<?php

declare(strict_types=1);

namespace App\Domain\Employee;

/**
 * Hasil penyimpanan data pegawai.
 *
 * Layer: Domain. Enum ini dipakai `EmployeeService` untuk melaporkan alasan
 * kegagalan tanpa melempar exception, sehingga controller dapat memilih pesan
 * dan pengalihan yang tepat.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-2 (PIN dan nomor pegawai unik).
 */
enum EmployeeSaveResult
{
    /** Pegawai berhasil dibuat atau diperbarui. */
    case Saved;

    /** Pegawai yang akan diubah tidak ditemukan. */
    case NotFound;

    /** Nomor pegawai sudah dipakai pegawai lain. */
    case DuplicateEmployeeNo;

    /** PIN sudah dipakai pegawai lain. */
    case DuplicatePin;

    /** Departemen yang dipilih tidak ada. */
    case InvalidDepartment;

    /** Data wajib kosong atau melebihi batas kolom. */
    case InvalidData;

    /** Tanggal tidak memakai format `Y-m-d` yang sah. */
    case InvalidDate;
}
