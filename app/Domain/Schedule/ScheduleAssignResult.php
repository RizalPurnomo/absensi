<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

/**
 * Hasil penugasan jadwal manual.
 *
 * Layer: Domain. Service mengembalikan nilai ini agar controller dapat memilih
 * pesan kesalahan yang sesuai tanpa mengetahui aturan validasi tanggal,
 * pegawai, shift, dan departemen.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-1 dan docs/TASKS.md T-014.
 */
enum ScheduleAssignResult
{
    /** Jadwal berhasil disimpan atau diperbarui. */
    case Saved;

    /** Tidak ada pegawai yang dipilih dan tidak ada departemen untuk penugasan massal. */
    case EmptySelection;

    /** Pegawai tidak ditemukan, nonaktif, atau di luar masa kerja yang dipilih. */
    case InvalidEmployee;

    /** Departemen yang dipilih tidak ada. */
    case InvalidDepartment;

    /** Shift tidak ditemukan atau sudah nonaktif. */
    case InvalidShift;

    /** Tanggal tidak memakai format `Y-m-d` yang sah. */
    case InvalidDate;

    /** Tanggal selesai lebih awal dari tanggal mulai atau rentang terlalu panjang. */
    case InvalidRange;

    /** Pegawai berada di luar departemen yang dipilih untuk penugasan massal. */
    case NotAllowed;
}
