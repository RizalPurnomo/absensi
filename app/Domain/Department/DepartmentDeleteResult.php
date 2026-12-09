<?php

declare(strict_types=1);

namespace App\Domain\Department;

/**
 * Hasil percobaan menghapus departemen.
 *
 * Layer: Domain (PHP murni). Departemen hanya boleh dihapus bila tidak lagi
 * dipakai pegawai, sub-departemen, akun pengguna, maupun kalender libur.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-1.
 */
enum DepartmentDeleteResult
{
    /** Departemen berhasil dihapus. */
    case Deleted;

    /** ID departemen tidak ditemukan. */
    case NotFound;

    /** Departemen masih memiliki pegawai. */
    case HasEmployees;

    /** Departemen masih memiliki sub-departemen. */
    case HasChildren;

    /** Departemen masih dipakai akun pengguna. */
    case HasUsers;

    /** Departemen masih dipakai kalender libur. */
    case HasHolidays;
}
