<?php

declare(strict_types=1);

namespace App\Domain\Auth;

/**
 * Hasil percobaan autentikasi.
 *
 * Nilai ini dipakai Controller untuk memilih pesan dan arah navigasi tanpa
 * mengetahui detail pemeriksaan password atau pembatasan percobaan.
 */
enum LoginOutcome: string
{
    case Success            = 'success';
    case InvalidCredentials = 'invalid_credentials';
    case Throttled          = 'throttled';
}
