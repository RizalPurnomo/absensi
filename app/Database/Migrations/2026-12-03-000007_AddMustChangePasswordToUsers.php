<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Menambah kolom `users.must_change_password` untuk mendukung kewajiban ganti
 * password pada login pertama (T-003).
 *
 * Kolom ini tidak ada di rancangan awal DATABASE.md, tetapi dibutuhkan agar
 * status "wajib ganti password" tersimpan per pengguna, bukan ditebak dari
 * hash password. DATABASE.md sudah diperbarui pada task yang sama.
 */
final class AddMustChangePasswordToUsers extends Migration
{
    /**
     * Menambahkan kolom penanda wajib ganti password setelah `password_hash`.
     */
    public function up(): void
    {
        $this->forge->addColumn('users', [
            'must_change_password' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'null'       => false,
                'default'    => 0,
                'after'      => 'password_hash',
            ],
        ]);
    }

    /**
     * Menghapus kolom penanda wajib ganti password.
     */
    public function down(): void
    {
        $this->forge->dropColumn('users', 'must_change_password');
    }
}
