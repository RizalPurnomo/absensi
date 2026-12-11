<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

/**
 * Hasil penyimpanan pola jadwal.
 *
 * Layer: Domain. Service mengembalikan nilai ini agar controller dapat memilih
 * pesan kesalahan yang sesuai tanpa mengetahui aturan validasi tanggal,
 * pegawai, siklus, shift, dan tumpang tindih pola.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-2 dan docs/TASKS.md T-015.
 */
enum PatternSaveResult
{
    /** Pola berhasil disimpan atau diperbarui. */
    case Saved;

    /** Pegawai tidak ditemukan atau sudah nonaktif. */
    case InvalidEmployee;

    /** Tanggal mulai/selesai tidak memakai format `Y-m-d` yang sah. */
    case InvalidDate;

    /** Tanggal selesai lebih awal dari tanggal mulai. */
    case InvalidRange;

    /** Panjang siklus di luar rentang 1-31 hari. */
    case InvalidCycle;

    /** Pola mingguan tidak dimulai pada hari Senin. */
    case InvalidWeeklyStart;

    /** Shift tidak ditemukan atau daftar hari pola tidak lengkap. */
    case InvalidDay;

    /** Rentang pola bertumpang tindih dengan pola lain milik pegawai yang sama. */
    case Overlap;

    /** Pola yang akan diubah tidak ditemukan. */
    case NotFound;
}
