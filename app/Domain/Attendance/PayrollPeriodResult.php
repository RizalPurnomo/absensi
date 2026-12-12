<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

/**
 * Hasil penguncian atau pembukaan kunci periode payroll.
 *
 * Layer: Domain. Memuat seluruh alasan kegagalan yang harus dibedakan
 * controller, termasuk aturan bahwa periode tidak boleh dikunci selama masih
 * ada baris `INCOMPLETE`/`PENDING` kecuali admin memaksa dengan catatan.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §5 dan §7.
 */
enum PayrollPeriodResult: string
{
    /** Periode berhasil dikunci. */
    case Locked = 'locked';

    /** Periode berhasil dibuka kuncinya. */
    case Unlocked = 'unlocked';

    /** Periode payroll tidak ditemukan. */
    case NotFound = 'not_found';

    /** Periode sudah dalam keadaan terkunci. */
    case AlreadyLocked = 'already_locked';

    /** Periode belum terkunci sehingga tidak perlu dibuka. */
    case AlreadyUnlocked = 'already_unlocked';

    /** Masih ada baris `INCOMPLETE`/`PENDING` pada periode. */
    case BlockedByPending = 'blocked_by_pending';

    /** Admin memaksa kunci tetapi catatan tertulis belum diisi. */
    case NoteRequired = 'note_required';

    /** Catatan tertulis melebihi panjang kolom `manual_note`. */
    case InvalidNote = 'invalid_note';

    /** Hanya admin yang boleh membuka kunci atau memaksa kunci. */
    case Forbidden = 'forbidden';

    /** Rentang tanggal tidak valid atau melebihi batas periode. */
    case InvalidPeriod = 'invalid_period';
}
