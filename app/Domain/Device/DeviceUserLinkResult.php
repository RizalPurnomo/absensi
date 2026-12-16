<?php

declare(strict_types=1);

namespace App\Domain\Device;

/**
 * Hasil penghubungan satu PIN pengguna mesin ke pegawai aplikasi.
 *
 * Layer: Domain (PHP murni). Controller memakai nilai ini untuk memilih pesan
 * umpan balik tanpa perlu mengetahui urutan penyimpanan di service.
 *
 * Aturan bisnis: docs/TASKS.md T-033 dan docs/ADMS_PROTOCOL.md §5.5.1.
 */
enum DeviceUserLinkResult
{
    /** PIN berhasil dihubungkan; log lama ikut diperbaiki dan diantrikan. */
    case Linked;

    /** Baris pengguna mesin sudah terhubung ke pegawai. */
    case AlreadyLinked;

    /** Baris `device_users` tidak ditemukan. */
    case UserNotFound;

    /** ID pegawai tujuan tidak ditemukan. */
    case EmployeeNotFound;
}
