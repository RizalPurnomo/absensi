<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/**
 * Model tabel `users`.
 *
 * Lapisan ini hanya menangani akses data akun pengguna. Aturan autentikasi dan
 * RBAC berada di `App\Services\AuthService` dan `App\Filters`.
 *
 * Aturan bisnis: roles mengikuti docs/PRD.md §2.3 dan docs/UI_REPORTS.md §7.1.
 */
final class UserModel extends Model
{
    /**
     * Nama tabel sumber data.
     *
     * @var string
     */
    protected $table = 'users';

    /**
     * Primary key tabel.
     *
     * @var string
     */
    protected $primaryKey = 'id';

    /**
     * Bentuk hasil query berupa array asosiatif.
     *
     * @var 'array'
     */
    protected $returnType = 'array';

    /**
     * Kolom yang boleh diisi melalui model.
     *
     * @var list<string>
     */
    protected $allowedFields = [
        'username',
        'password_hash',
        'must_change_password',
        'name',
        'role',
        'department_id',
        'is_active',
        'last_login_at',
    ];

    /**
     * Memakai kolom timestamp CI4.
     *
     * @var bool
     */
    protected $useTimestamps = true;

    /**
     * Kolom waktu pembuatan baris.
     *
     * @var string
     */
    protected $createdField = 'created_at';

    /**
     * Kolom waktu pembaruan baris.
     *
     * @var string
     */
    protected $updatedField = 'updated_at';

    /**
     * Mencari pengguna aktif berdasarkan username.
     *
     * @param string $username username yang dicari (peka huruf besar/kecil)
     *
     * @return array<string, mixed>|null baris pengguna, atau null bila tidak ada/tidak aktif
     *
     * Contoh: "admin" -> ['id' => 1, 'role' => 'admin', ...].
     */
    public function findActiveByUsername(string $username): ?array
    {
        $row = $this->where('username', $username)->where('is_active', 1)->first();

        return is_array($row) ? $row : null;
    }

    /**
     * Mengambil pengguna berdasarkan id tanpa memeriksa status aktif.
     *
     * @param int $id primary key pengguna
     *
     * @return array<string, mixed>|null baris pengguna, atau null bila tidak ada
     */
    public function findById(int $id): ?array
    {
        $row = $this->find($id);

        return is_array($row) ? $row : null;
    }

    /**
     * Memperbarui hash password dan menghapus status wajib ganti password.
     *
     * @param int    $id           primary key pengguna
     * @param string $passwordHash hash password baru hasil password_hash()
     *
     * @return bool true bila baris berhasil diperbarui
     */
    public function updatePassword(int $id, string $passwordHash): bool
    {
        return $this->update($id, [
            'password_hash'        => $passwordHash,
            'must_change_password' => 0,
        ]);
    }
}
