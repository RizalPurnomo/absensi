<?php

declare(strict_types=1);

namespace App\Domain\Api;

use App\Domain\Attendance\AttendanceStatus;

/**
 * Endpoint baca API eksternal beserta kumpulan filter yang diizinkan.
 *
 * Layer: Domain. Dipakai validator query agar aturan tiap endpoint didefinisikan
 * di satu tempat, bukan tersebar di controller.
 *
 * Aturan bisnis: docs/API.md bagian 2–3.
 */
enum ApiReadEndpoint: string
{
    /** Master pegawai; tidak membutuhkan rentang tanggal. */
    case Employees = 'employees';

    /** Laporan kehadiran harian; membutuhkan rentang tanggal. */
    case AttendanceReport = 'attendance_report';

    /** Log tap mentah; membutuhkan rentang tanggal dan filter PIN. */
    case RawData = 'raw_data';

    /**
     * Menentukan apakah endpoint mewajibkan `start_date` dan `end_date`.
     *
     * @return bool true bila rentang tanggal wajib diisi
     */
    public function requiresDateRange(): bool
    {
        return match ($this) {
            self::Employees        => false,
            self::AttendanceReport => true,
            self::RawData          => true,
        };
    }

    /**
     * Menentukan daftar nilai status yang diizinkan untuk filter `status`.
     *
     * @return list<string> nilai status valid, atau kosong bila endpoint tidak punya filter status
     */
    public function allowedStatuses(): array
    {
        return match ($this) {
            self::Employees        => ['active', 'inactive'],
            self::AttendanceReport => AttendanceStatus::values(),
            self::RawData          => [],
        };
    }
}
