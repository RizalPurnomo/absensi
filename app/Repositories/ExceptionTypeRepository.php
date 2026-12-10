<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Akses data master jenis exception.
 *
 * Layer: Repository. Seluruh query memakai Query Builder ter-bind. Service di
 * atasnya mengurus validasi kode/nama, keunikan kode, status aktif, dan syarat
 * hapus.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5 dan docs/DATABASE.md.
 */
final class ExceptionTypeRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah jenis exception yang cocok dengan pencarian dan status.
     *
     * @param string $search kata kunci kode/nama, atau string kosong
     * @param string $status `active`, `inactive`, atau string kosong untuk semua
     *
     * @return int jumlah jenis exception
     */
    public function countAll(string $search, string $status): int
    {
        $builder = $this->db->table('exception_types');
        $this->applyFilters($builder, $search, $status);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman jenis exception terurut berdasarkan nama.
     *
     * @param string $search kata kunci kode/nama, atau string kosong
     * @param string $status `active`, `inactive`, atau string kosong
     * @param int    $limit  jumlah baris maksimum
     * @param int    $offset jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris jenis exception
     */
    public function findPage(string $search, string $status, int $limit, int $offset): array
    {
        $builder = $this->db->table('exception_types')
            ->select(
                'id, code, name, counts_as_present, is_paid, requires_attachment, '
                . 'is_active, created_at, updated_at',
            );

        $this->applyFilters($builder, $search, $status);

        $rows = $builder
            ->orderBy('name', 'ASC')
            ->orderBy('code', 'ASC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mencari satu jenis exception berdasarkan ID.
     *
     * @param int $id ID jenis exception
     *
     * @return array<string, mixed>|null baris jenis exception, atau null bila tidak ada
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->table('exception_types')
            ->select(
                'id, code, name, counts_as_present, is_paid, requires_attachment, '
                . 'is_active, created_at, updated_at',
            )
            ->where('id', $id)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Memeriksa apakah kode jenis exception sudah dipakai.
     *
     * @param string   $code      kode yang diperiksa
     * @param int|null $excludeId ID yang sedang diubah, atau null saat membuat baru
     *
     * @return bool true bila kode sudah dipakai
     */
    public function codeExists(string $code, ?int $excludeId = null): bool
    {
        $builder = $this->db->table('exception_types')->where('code', $code);

        if ($excludeId !== null) {
            $builder->where('id !=', $excludeId);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * Memeriksa apakah jenis exception masih dipakai data lain.
     *
     * Pemakaian diperiksa pada pengajuan pegawai dan hasil kehadiran karena
     * keduanya memiliki foreign key ke `exception_types`.
     *
     * @param int $id ID jenis exception
     *
     * @return bool true bila masih dipakai
     */
    public function isInUse(int $id): bool
    {
        $tables = ['employee_exceptions', 'attendance_daily'];

        foreach ($tables as $table) {
            if ($this->db->table($table)->where('exception_type_id', $id)->countAllResults() > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Menyimpan jenis exception baru.
     *
     * @param array<string, mixed> $data kolom yang sudah tervalidasi
     *
     * @return int ID jenis exception baru
     */
    public function insert(array $data): int
    {
        $this->db->table('exception_types')->insert($data);

        return (int) $this->db->insertID();
    }

    /**
     * Memperbarui satu jenis exception.
     *
     * @param int                  $id   ID jenis exception
     * @param array<string, mixed> $data kolom yang diubah
     */
    public function update(int $id, array $data): void
    {
        $this->db->table('exception_types')->where('id', $id)->update($data);
    }

    /**
     * Mengubah status aktif satu jenis exception.
     *
     * @param int    $id        ID jenis exception
     * @param bool   $isActive  true untuk mengaktifkan
     * @param string $updatedAt waktu perubahan format `Y-m-d H:i:s`
     */
    public function setActive(int $id, bool $isActive, string $updatedAt): void
    {
        $this->db->table('exception_types')->where('id', $id)->update([
            'is_active'  => $isActive ? 1 : 0,
            'updated_at' => $updatedAt,
        ]);
    }

    /**
     * Menghapus satu jenis exception.
     *
     * @param int $id ID jenis exception
     */
    public function delete(int $id): void
    {
        $this->db->table('exception_types')->where('id', $id)->delete();
    }

    /**
     * Menambahkan filter pencarian dan status pada query.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder query builder
     * @param string                                    $search  kata kunci, atau string kosong
     * @param string                                    $status  `active`, `inactive`, atau string kosong
     */
    private function applyFilters(BaseBuilder $builder, string $search, string $status): void
    {
        $keyword = trim($search);

        if ($keyword !== '') {
            $builder->groupStart()
                ->like('code', $keyword)
                ->orLike('name', $keyword)
                ->groupEnd();
        }

        if ($status === 'active') {
            $builder->where('is_active', 1);
        } elseif ($status === 'inactive') {
            $builder->where('is_active', 0);
        }
    }
}
