<?php

declare(strict_types=1);

namespace App\Domain\Department;

/**
 * Hasil percobaan menyimpan departemen baru atau perubahan departemen.
 *
 * Layer: Domain (PHP murni). Controller memakai nilai ini untuk memilih pesan
 * kesalahan tanpa perlu mengetahui aturan hierarki di service.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-1.
 */
enum DepartmentSaveResult
{
    /** Departemen berhasil disimpan. */
    case Saved;

    /** ID departemen yang akan diubah tidak ditemukan. */
    case NotFound;

    /** Kode departemen sudah dipakai departemen lain. */
    case DuplicateCode;

    /** Induk yang dipilih tidak ada. */
    case InvalidParent;

    /** Induk yang dipilih adalah dirinya sendiri atau turunannya. */
    case ParentCycle;

    /** Kepala departemen yang dipilih tidak ada. */
    case InvalidHeadEmployee;
}
