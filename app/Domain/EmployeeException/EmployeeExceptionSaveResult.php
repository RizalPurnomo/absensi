<?php

declare(strict_types=1);

namespace App\Domain\EmployeeException;

/**
 * Hasil penyimpanan pengajuan exception pegawai.
 *
 * Layer: Domain. Service melaporkan kegagalan validasi tanpa melempar exception
 * agar controller dapat mempertahankan input form dan menampilkan pesan yang
 * sesuai.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5 dan docs/TASKS.md T-013.
 */
enum EmployeeExceptionSaveResult
{
    /** Pengajuan berhasil dibuat atau diperbarui. */
    case Saved;

    /** Pengajuan yang akan diubah tidak ditemukan atau di luar wewenang. */
    case NotFound;

    /** Pegawai tidak ditemukan atau tidak aktif. */
    case InvalidEmployee;

    /** Jenis exception tidak ditemukan atau sudah nonaktif. */
    case InvalidType;

    /** Tanggal tidak memakai format `Y-m-d` yang sah. */
    case InvalidDate;

    /** Tanggal selesai lebih awal dari tanggal mulai. */
    case InvalidRange;

    /** Rentang jam parsial tidak lengkap, tidak masuk akal, atau lebih dari sehari. */
    case InvalidPartial;

    /** Alasan melebihi panjang kolom. */
    case InvalidReason;

    /** Pengajuan bertumpang tindih dengan exception approved pegawai yang sama. */
    case Overlap;

    /** Pegawai berada di luar departemen supervisor yang mengakses. */
    case NotAllowed;
}
