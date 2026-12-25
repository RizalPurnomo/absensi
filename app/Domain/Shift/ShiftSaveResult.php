<?php

declare(strict_types=1);

namespace App\Domain\Shift;

/**
 * Hasil penyimpanan shift kerja.
 *
 * Layer: Domain. Service mengembalikan nilai ini agar controller dapat memilih
 * pesan kesalahan tanpa mengetahui aturan jam, lintas hari, dan istirahat.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-4 dan docs/TASKS.md T-012.
 */
enum ShiftSaveResult
{
    /** Shift berhasil dibuat atau diperbarui. */
    case Saved;

    /** Shift yang akan diubah tidak ditemukan. */
    case NotFound;

    /** Kode shift sudah dipakai shift lain. */
    case DuplicateCode;

    /** Kode kosong, terlalu panjang, atau memuat karakter terlarang. */
    case InvalidCode;

    /** Nama kosong atau melebihi batas kolom. */
    case InvalidName;

    /** Jam masuk/pulang tidak valid atau sama. */
    case InvalidTime;

    /** Hubungan jam masuk dan pulang tidak sesuai penanda lintas hari. */
    case InvalidOvernight;

    /** Istirahat tidak berada di dalam rentang shift. */
    case InvalidBreak;

    /** Nilai menit negatif, bukan angka, atau melebihi batas kolom. */
    case InvalidNumber;

    /** Warna tidak berformat `#RRGGBB`. */
    case InvalidColor;

    /** Hari default memuat nilai di luar 1–7 (Senin–Minggu). */
    case InvalidDefaultDay;

    /** Hari default sudah dipakai shift aktif lain. */
    case DuplicateDefaultDay;
}
