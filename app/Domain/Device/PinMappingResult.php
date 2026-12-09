<?php

declare(strict_types=1);

namespace App\Domain\Device;

/**
 * Hasil percobaan menghubungkan PIN mesin yang belum terdaftar ke pegawai.
 *
 * Layer: Domain (PHP murni). Controller memakai nilai ini untuk memilih pesan
 * umpan balik tanpa perlu mengetahui aturan pemetaan di service.
 *
 * Aturan bisnis: docs/TASKS.md T-008 dan docs/DATABASE.md (kolom
 * `raw_logs.employee_id`).
 */
enum PinMappingResult
{
    /** PIN berhasil dipetakan dan log lama masuk antrian kalkulasi. */
    case Mapped;

    /** PIN tidak memiliki log yang belum terpetakan. */
    case PinNotFound;

    /** ID pegawai tujuan tidak ditemukan. */
    case EmployeeNotFound;
}
