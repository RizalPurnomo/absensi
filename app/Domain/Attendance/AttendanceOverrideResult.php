<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

/**
 * Hasil penyimpanan override manual baris kehadiran.
 *
 * Layer: Domain. Controller menerjemahkan nilai enum ini menjadi pesan flash
 * tanpa perlu mengetahui aturan validasi di service.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §5 (override manual).
 */
enum AttendanceOverrideResult: string
{
    /** Override tersimpan beserta audit log. */
    case Saved = 'saved';

    /** Baris `attendance_daily` tidak ditemukan. */
    case NotFound = 'not_found';

    /** Baris berada pada periode terkunci sehingga tidak boleh diubah. */
    case Locked = 'locked';

    /** Status yang dikirim bukan status kehadiran yang dikenal. */
    case InvalidStatus = 'invalid_status';

    /** Menit yang dikirim bukan bilangan bulat non-negatif. */
    case InvalidMinutes = 'invalid_minutes';

    /** Catatan manual wajib diisi. */
    case NoteRequired = 'note_required';

    /** Catatan manual melebihi panjang kolom `manual_note`. */
    case InvalidNote = 'invalid_note';

    /** Tidak ada status maupun menit yang diubah pada form override. */
    case NoChanges = 'no_changes';

    /** Tanggal kerja tidak valid. */
    case InvalidDate = 'invalid_date';
}
