<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Akses data departemen beserta relasi induk dan kepala departemen.
 *
 * Layer: Repository. Seluruh query memakai Query Builder ter-bind; service di
 * atasnya mengurus validasi hierarki, keunikan kode, dan aturan hapus.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-1 dan docs/DATABASE.md.
 */
final class DepartmentRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah departemen yang cocok dengan pencarian.
     *
     * @param string $search kata kunci kode/nama, atau string kosong untuk semua
     *
     * @return int jumlah departemen
     */
    public function countAll(string $search): int
    {
        $builder = $this->db->table('departments d');
        $this->applySearch($builder, $search);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman departemen beserta nama induk dan kepala.
     *
     * @param string $search kata kunci kode/nama, atau string kosong
     * @param int    $limit  jumlah baris maksimum
     * @param int    $offset jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris departemen terurut berdasarkan nama
     */
    public function findPage(string $search, int $limit, int $offset): array
    {
        $builder = $this->db->table('departments d')
            ->select(
                'd.id, d.parent_id, d.code, d.name, d.head_employee_id, '
                . 'd.created_at, d.updated_at, p.name AS parent_name, e.name AS head_name',
                false,
            )
            ->join('departments p', 'p.id = d.parent_id', 'left')
            ->join('employees e', 'e.id = d.head_employee_id', 'left');

        $this->applySearch($builder, $search);

        $rows = $builder
            ->orderBy('d.name', 'ASC')
            ->orderBy('d.code', 'ASC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mencari satu departemen berdasarkan ID.
     *
     * @param int $id ID departemen
     *
     * @return array<string, mixed>|null baris departemen, atau null bila tidak ada
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->table('departments')
            ->select('id, parent_id, code, name, head_employee_id, created_at, updated_at')
            ->where('id', $id)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mengambil seluruh departemen untuk peta hierarki dan pilihan induk.
     *
     * @return list<array<string, mixed>> baris minimal `id`, `parent_id`, `code`, `name`
     */
    public function findAll(): array
    {
        $rows = $this->db->table('departments')
            ->select('id, parent_id, code, name')
            ->orderBy('name', 'ASC')
            ->orderBy('code', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil pegawai yang dapat dipilih sebagai kepala departemen.
     *
     * Seluruh pegawai diambil, termasuk yang nonaktif, karena kepala lama
     * dapat tetap tercatat sampai diganti.
     *
     * @return list<array<string, mixed>> baris `id`, `employee_no`, `name`, `status`
     */
    public function findEmployeeOptions(): array
    {
        $rows = $this->db->table('employees')
            ->select('id, employee_no, name, status')
            ->orderBy('name', 'ASC')
            ->orderBy('employee_no', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Memeriksa apakah kode departemen sudah dipakai.
     *
     * @param string   $code      kode yang diperiksa
     * @param int|null $excludeId ID departemen yang sedang diubah, atau null saat membuat baru
     *
     * @return bool true bila kode sudah dipakai
     */
    public function codeExists(string $code, ?int $excludeId = null): bool
    {
        $builder = $this->db->table('departments')->where('code', $code);

        if ($excludeId !== null) {
            $builder->where('id !=', $excludeId);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * Memeriksa keberadaan pegawai untuk kepala departemen.
     *
     * @param int $employeeId ID pegawai
     *
     * @return bool true bila pegawai ada
     */
    public function employeeExists(int $employeeId): bool
    {
        return $this->db->table('employees')->where('id', $employeeId)->countAllResults() > 0;
    }

    /**
     * Memeriksa apakah departemen masih memiliki sub-departemen.
     *
     * @param int $id ID departemen
     *
     * @return bool true bila masih ada anak
     */
    public function hasChildren(int $id): bool
    {
        return $this->db->table('departments')->where('parent_id', $id)->countAllResults() > 0;
    }

    /**
     * Memeriksa apakah departemen masih memiliki pegawai.
     *
     * @param int $id ID departemen
     *
     * @return bool true bila masih ada pegawai
     */
    public function hasEmployees(int $id): bool
    {
        return $this->db->table('employees')->where('department_id', $id)->countAllResults() > 0;
    }

    /**
     * Memeriksa apakah departemen masih dipakai akun pengguna.
     *
     * @param int $id ID departemen
     *
     * @return bool true bila masih dipakai akun
     */
    public function hasUsers(int $id): bool
    {
        return $this->db->table('users')->where('department_id', $id)->countAllResults() > 0;
    }

    /**
     * Memeriksa apakah departemen masih dipakai kalender libur.
     *
     * @param int $id ID departemen
     *
     * @return bool true bila masih dipakai hari libur
     */
    public function hasHolidays(int $id): bool
    {
        return $this->db->table('holidays')->where('department_id', $id)->countAllResults() > 0;
    }

    /**
     * Menyimpan departemen baru.
     *
     * @param array<string, mixed> $data kolom departemen yang sudah tervalidasi
     *
     * @return int ID departemen baru
     */
    public function insert(array $data): int
    {
        $this->db->table('departments')->insert($data);

        return (int) $this->db->insertID();
    }

    /**
     * Memperbarui satu departemen.
     *
     * @param int                  $id   ID departemen
     * @param array<string, mixed> $data kolom yang diubah
     */
    public function update(int $id, array $data): void
    {
        $this->db->table('departments')->where('id', $id)->update($data);
    }

    /**
     * Menghapus satu departemen.
     *
     * @param int $id ID departemen
     */
    public function delete(int $id): void
    {
        $this->db->table('departments')->where('id', $id)->delete();
    }

    /**
     * Menambahkan filter pencarian kode atau nama pada query.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder query builder
     * @param string                                    $search  kata kunci, atau string kosong
     */
    private function applySearch(BaseBuilder $builder, string $search): void
    {
        $keyword = trim($search);

        if ($keyword === '') {
            return;
        }

        $builder->groupStart()
            ->like('d.code', $keyword)
            ->orLike('d.name', $keyword)
            ->groupEnd();
    }
}
