<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * Akses data akun pengguna pada tabel `users`.
 *
 * Layer: Repository. Query daftar menggabungkan nama departemen dan memakai
 * Query Builder ter-bind; penulisan data selalu menyertakan waktu audit yang
 * diinjeksikan agar dapat diuji tanpa bergantung pada jam sistem.
 *
 * Aturan bisnis: docs/PRD.md §2.3 dan docs/DATABASE.md.
 */
final class UserRepository
{
    /** Kolom daftar akun beserta nama departemen. */
    private const LIST_COLUMNS = 'users.id, users.username, users.name, users.role, '
        . 'users.department_id, users.is_active, users.must_change_password, '
        . 'users.last_login_at, users.created_at, users.updated_at, '
        . 'departments.name AS department_name';

    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah akun yang cocok dengan pencarian.
     *
     * @param string $search kata kunci username/nama, atau string kosong
     *
     * @return int jumlah akun yang cocok
     */
    public function countFiltered(string $search): int
    {
        $builder = $this->listBuilder();
        $this->applySearch($builder, $search);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman akun beserta nama departemen.
     *
     * @param string $search kata kunci username/nama, atau string kosong
     * @param int    $limit  jumlah baris maksimum
     * @param int    $offset jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris akun terurut username
     */
    public function list(string $search, int $limit, int $offset): array
    {
        $builder = $this->listBuilder();
        $this->applySearch($builder, $search);
        $rows = $builder->orderBy('users.id', 'ASC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mencari satu akun beserta nama departemen.
     *
     * @param int $id ID akun
     *
     * @return array<string, mixed>|null baris akun, atau null bila tidak ada
     */
    public function find(int $id): ?array
    {
        $row = $this->listBuilder()
            ->where('users.id', $id)
            ->get()
            ->getRowArray();

        return is_array($row) ? (array) $row : null;
    }

    /**
     * Memeriksa apakah username sudah dipakai akun lain.
     *
     * @param string   $username  username yang diperiksa
     * @param int|null $excludeId ID akun yang sedang diubah, atau null saat membuat baru
     *
     * @return bool true bila username sudah dipakai
     */
    public function usernameExists(string $username, ?int $excludeId = null): bool
    {
        $builder = $this->db->table('users')->where('username', $username);

        if ($excludeId !== null) {
            $builder->where('id !=', $excludeId);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * Memeriksa apakah departemen yang dipilih masih ada.
     *
     * @param int $departmentId ID departemen yang diperiksa
     *
     * @return bool true bila departemen ditemukan
     */
    public function departmentExists(int $departmentId): bool
    {
        return $this->db->table('departments')
            ->where('id', $departmentId)
            ->countAllResults() > 0;
    }

    /**
     * Menyimpan akun baru.
     *
     * @param array<string, mixed> $data    kolom akun tanpa waktu
     * @param DateTimeImmutable    $now     waktu pembuatan
     *
     * @return int ID akun baru
     */
    public function insert(array $data, DateTimeImmutable $now): int
    {
        $timestamp = $now->format('Y-m-d H:i:s');
        $this->db->table('users')->insert($data + [
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * Memperbarui kolom akun yang diberikan.
     *
     * @param int                  $id   ID akun
     * @param array<string, mixed> $data kolom yang diubah
     * @param DateTimeImmutable    $now  waktu perubahan
     */
    public function update(int $id, array $data, DateTimeImmutable $now): void
    {
        $this->db->table('users')
            ->where('id', $id)
            ->update($data + ['updated_at' => $now->format('Y-m-d H:i:s')]);
    }

    /**
     * Menyusun query dasar daftar akun.
     *
     * @return BaseBuilder<BaseConnection<mixed, mixed>> builder dengan join departemen
     */
    private function listBuilder(): BaseBuilder
    {
        return $this->db->table('users')
            ->select(self::LIST_COLUMNS)
            ->join('departments', 'departments.id = users.department_id', 'left');
    }

    /**
     * Menerapkan pencarian username atau nama ke builder.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder builder daftar akun
     * @param string                                    $search  kata kunci, boleh kosong
     */
    private function applySearch(BaseBuilder $builder, string $search): void
    {
        if ($search === '') {
            return;
        }

        $builder->groupStart()
            ->like('users.username', $search)
            ->orLike('users.name', $search)
            ->groupEnd();
    }
}
