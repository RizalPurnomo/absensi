<?php

declare(strict_types=1);

namespace App\Domain\Device;

/**
 * Hasil pembuatan pegawai baru dari satu baris pengguna mesin.
 *
 * Layer: Domain (PHP murni). Enum ini menerjemahkan hasil `EmployeeService`
 * menjadi status yang dapat dipetakan controller ke pesan flash dan
 * pengalihan, tanpa menampilkan detail penyimpanan ke lapisan tampilan.
 *
 * Aturan bisnis: docs/TASKS.md T-033 dan docs/PRD.md FR-MD-2.
 */
enum DeviceUserCreateResult
{
    /** Pegawai dibuat dan PIN mesin langsung dihubungkan. */
    case Created;

    /** Baris `device_users` tidak ditemukan. */
    case UserNotFound;

    /** Baris pengguna mesin sudah terhubung ke pegawai lain. */
    case AlreadyLinked;

    /** Nomor pegawai sudah dipakai pegawai lain. */
    case DuplicateEmployeeNo;

    /** PIN mesin sudah dipakai pegawai lain. */
    case DuplicatePin;

    /** Departemen yang dipilih tidak ada. */
    case InvalidDepartment;

    /** Data wajib kosong atau melebihi batas kolom. */
    case InvalidData;

    /** Tanggal tidak memakai format `Y-m-d` yang sah. */
    case InvalidDate;
}
