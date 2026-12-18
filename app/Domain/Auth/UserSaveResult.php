<?php

declare(strict_types=1);

namespace App\Domain\Auth;

/**
 * Hasil penyimpanan akun pengguna dari halaman admin.
 *
 * Layer: Domain (PHP murni). Enum ini dipakai controller untuk memilih pesan
 * tanpa mengulang aturan bisnis di lapisan HTTP.
 *
 * Aturan bisnis: docs/PRD.md §2.3 dan docs/DECISIONS.md T-036.
 */
enum UserSaveResult: string
{
    /** Data berhasil disimpan. */
    case Saved = 'saved';

    /** Pengguna yang diubah tidak ditemukan. */
    case NotFound = 'not_found';

    /** Username sudah dipakai akun lain. */
    case DuplicateUsername = 'duplicate_username';

    /** Role supervisor wajib memiliki departemen yang valid. */
    case InvalidDepartment = 'invalid_department';

    /** Role yang dipilih tidak dikenal. */
    case InvalidRole = 'invalid_role';

    /** Aksi akan mengunci atau menurunkan akun sendiri. */
    case CannotModifySelf = 'cannot_modify_self';

    /** Input wajib kosong atau password terlalu pendek. */
    case InvalidInput = 'invalid_input';
}
