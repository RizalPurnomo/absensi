<?php

declare(strict_types=1);

namespace App\Domain\Auth;

/**
 * Peran pengguna yang diakui aplikasi absensi.
 *
 * Nilai enum sama dengan isi kolom `users.role` dan argumen filter `role`.
 * Enum ini dipakai untuk logika presentasi (misalnya menu) agar daftar role
 * tidak ditulis sebagai string berulang di banyak tempat.
 *
 * Aturan bisnis: docs/PRD.md §2.3 (pengguna dan peran).
 */
enum Role: string
{
    case Admin = 'admin';
    case Hr = 'hr';
    case Supervisor = 'supervisor';

    /**
     * Mengembalikan label peran untuk ditampilkan di antarmuka.
     *
     * @return string label peran berbahasa Indonesia
     *
     * Contoh: Role::Hr->label() => "HR".
     */
    public function label(): string
    {
        return match ($this) {
            self::Admin      => 'Admin',
            self::Hr         => 'HR',
            self::Supervisor => 'Supervisor',
        };
    }
}
