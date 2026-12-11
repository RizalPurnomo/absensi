<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

/**
 * Cara menghitung keterlambatan setelah melewati toleransi shift.
 *
 * Layer: Domain. Nilai berasal dari `settings.late_mode` dan dibaca oleh
 * `PolicyFactory`.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 4.2.
 */
enum LateMode: string
{
    /** Seluruh menit sejak jam masuk dihitung sebagai terlambat. */
    case FromStart = 'from_start';

    /** Hanya kelebihan di atas toleransi yang dihitung terlambat. */
    case ExcessOnly = 'excess_only';
}
