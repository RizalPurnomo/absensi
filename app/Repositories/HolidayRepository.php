<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Akses data kalender libur beserta relasi departemennya.
 *
 * Layer: Repository. Seluruh query memakai Query Builder ter-bind. Service di
 * atasnya mengurus validasi tanggal, keunikan tanggal per lingkup, dan
 * penentuan pegawai yang perlu dihitung ulang.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-3 dan docs/DATABASE.md.
 */
final class HolidayRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah hari libur yang cocok dengan filter.
     *
     * @param string    $search kata kunci nama, atau string kosong
     * @param string    $type   jenis libur, atau string kosong untuk semua
     * @param string    $scope  `global`, ID departemen, atau string kosong untuk semua
     * @param int|null  $year   tahun kalender, atau null untuk semua tahun
     *
     * @return int jumlah hari libur
     */
    public function countAll(string $search, string $type, string $scope, ?int $year): int
    {
        $builder = $this->db->table('holidays h');
        $this->applyFilters($builder, $search, $type, $scope, $year);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman hari libur beserta kode dan nama departemen.
     *
     * @param string   $search  kata kunci nama, atau string kosong
     * @param string   $type    jenis libur, atau string kosong
     * @param string   $scope   `global`, ID departemen, atau string kosong
     * @param int|null $year    tahun kalender, atau null
     * @param int      $limit   jumlah baris maksimum
     * @param int      $offset  jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris libur terurut berdasarkan tanggal
     */
    public function findPage(
        string $search,
        string $type,
        string $scope,
        ?int $year,
        int $limit,
        int $offset,
    ): array {
        $builder = $this->db->table('holidays h')
            ->select(
                'h.id, h.holiday_date, h.name, h.type, h.department_id, '
                . 'h.created_at, h.updated_at, d.code AS department_code, d.name AS department_name',
                false,
            )
            ->join('departments d', 'd.id = h.department_id', 'left');

        $this->applyFilters($builder, $search, $type, $scope, $year);

        $rows = $builder
            ->orderBy('h.holiday_date', 'ASC')
            ->orderBy('h.name', 'ASC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mencari satu hari libur berdasarkan ID.
     *
     * @param int $id ID hari libur
     *
     * @return array<string, mixed>|null baris hari libur, atau null bila tidak ada
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->table('holidays')
            ->select('id, holiday_date, name, type, department_id, created_at, updated_at')
            ->where('id', $id)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mengambil departemen untuk filter dan pilihan form.
     *
     * @return list<array<string, mixed>> baris `id`, `code`, `name` terurut nama
     */
    public function findDepartmentOptions(): array
    {
        $rows = $this->db->table('departments')
            ->select('id, code, name')
            ->orderBy('name', 'ASC')
            ->orderBy('code', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Memeriksa keberadaan departemen.
     *
     * @param int $id ID departemen
     *
     * @return bool true bila departemen ada
     */
    public function departmentExists(int $id): bool
    {
        return $this->db->table('departments')->where('id', $id)->countAllResults() > 0;
    }

    /**
     * Memeriksa apakah tanggal sudah dipakai pada lingkup yang sama.
     *
     * Lingkup `null` berarti berlaku untuk semua departemen. Tanggal yang sama
     * masih boleh dipakai pada departemen lain karena unique key database
     * memakai pasangan (tanggal, lingkup).
     *
     * @param string   $date         tanggal format `Y-m-d`
     * @param int|null $departmentId ID departemen, atau null untuk semua departemen
     * @param int|null $excludeId    ID hari libur yang sedang diubah, atau null
     *
     * @return bool true bila kombinasi tanggal dan lingkup sudah ada
     */
    public function scopeExists(string $date, ?int $departmentId, ?int $excludeId = null): bool
    {
        $builder = $this->db->table('holidays')->where('holiday_date', $date);

        if ($departmentId === null) {
            $builder->where('department_id', null);
        } else {
            $builder->where('department_id', $departmentId);
        }

        if ($excludeId !== null) {
            $builder->where('id !=', $excludeId);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * Memeriksa apakah tanggal merah berlaku untuk sebuah departemen.
     *
     * Tanggal merah global (`department_id` NULL) berlaku untuk semua
     * departemen; tanggal merah departemen hanya berlaku untuk departemen itu.
     *
     * @param string $date         tanggal yang diperiksa format `Y-m-d`
     * @param int    $departmentId ID departemen pegawai
     *
     * @return bool true bila ada tanggal merah global atau departemen pada tanggal itu
     */
    public function existsForEmployeeOn(string $date, int $departmentId): bool
    {
        return $this->db->table('holidays')
            ->where('holiday_date', $date)
            ->groupStart()
            ->where('department_id', null)
            ->orWhere('department_id', $departmentId)
            ->groupEnd()
            ->countAllResults() > 0;
    }

    /**
     * Mengambil daftar tanggal libur yang berlaku pada rentang.
     *
     * Tanggal merah global berlaku untuk semua departemen. Bila `$departmentId`
     * diisi, libur departemen tersebut juga ikut. Bila null, semua tanggal
     * libur (global maupun departemen mana pun) dikembalikan agar header grid
     * dapat menandai tanggal merah saat menampilkan semua departemen.
     *
     * Aturan bisnis: docs/BUSINESS_RULES.md bagian 3 butir 2 dan docs/PRD.md FR-MD-3.
     *
     * @param string   $startDate    tanggal awal `Y-m-d`
     * @param string   $endDate      tanggal akhir `Y-m-d`
     * @param int|null $departmentId ID departemen, atau null untuk semua lingkup
     *
     * @return list<string> tanggal `Y-m-d` unik yang memiliki libur berlaku
     */
    public function findDatesInRange(string $startDate, string $endDate, ?int $departmentId): array
    {
        $builder = $this->db->table('holidays')
            ->select('holiday_date')
            ->where('holiday_date >=', $startDate)
            ->where('holiday_date <=', $endDate);

        if ($departmentId !== null) {
            $builder->groupStart()
                ->where('department_id', null)
                ->orWhere('department_id', $departmentId)
                ->groupEnd();
        }

        $rows = $builder
            ->groupBy('holiday_date')
            ->orderBy('holiday_date', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): string => (string) $row['holiday_date'], $rows);
    }

    /**
     * Mengambil peta tanggal libur per lingkup untuk rentang.
     *
     * Dipakai grid jadwal agar sel tahu apakah tanggal libur berlaku untuk
     * departemen pegawai tertentu (global atau departemen sendiri).
     *
     * @param string $startDate tanggal awal `Y-m-d`
     * @param string $endDate   tanggal akhir `Y-m-d`
     *
     * @return array{global: list<string>, by_department: array<int, list<string>>}
     */
    public function findHolidayScopeMap(string $startDate, string $endDate): array
    {
        $rows = $this->db->table('holidays')
            ->select('holiday_date, department_id')
            ->where('holiday_date >=', $startDate)
            ->where('holiday_date <=', $endDate)
            ->orderBy('holiday_date', 'ASC')
            ->get()
            ->getResultArray();

        $global = [];
        $byDept = [];

        foreach ($rows as $row) {
            $date = (string) $row['holiday_date'];
            $dept = $row['department_id'];

            if ($dept === null) {
                $global[$date] = $date;
                continue;
            }

            $byDept[(int) $dept][$date] = $date;
        }

        return [
            'global'        => array_values($global),
            'by_department' => array_map(static fn (array $dates): array => array_values($dates), $byDept),
        ];
    }

    /**
     * Menyimpan hari libur baru.
     *
     * @param array<string, mixed> $data kolom hari libur yang sudah tervalidasi
     *
     * @return int ID hari libur baru
     */
    public function insert(array $data): int
    {
        $this->db->table('holidays')->insert($data);

        return (int) $this->db->insertID();
    }

    /**
     * Memperbarui satu hari libur.
     *
     * @param int                  $id   ID hari libur
     * @param array<string, mixed> $data kolom yang diubah
     */
    public function update(int $id, array $data): void
    {
        $this->db->table('holidays')->where('id', $id)->update($data);
    }

    /**
     * Menghapus satu hari libur.
     *
     * @param int $id ID hari libur
     */
    public function delete(int $id): void
    {
        $this->db->table('holidays')->where('id', $id)->delete();
    }

    /**
     * Mengambil pegawai aktif yang masa kerjanya mencakup tanggal libur.
     *
     * Pegawai nonaktif dan tanggal di luar rentang `join_date`/`resign_date`
     * tidak dihitung, sesuai BUSINESS_RULES A5. Bila `departmentId` diisi,
     * hanya pegawai departemen tersebut yang dikembalikan.
     *
     * @param string   $date         tanggal libur format `Y-m-d`
     * @param int|null $departmentId ID departemen, atau null untuk semua departemen
     *
     * @return list<int> ID pegawai yang perlu dihitung ulang
     */
    public function findAffectedEmployeeIds(string $date, ?int $departmentId): array
    {
        $builder = $this->db->table('employees')
            ->select('id')
            ->where('status', 'active')
            ->groupStart()
            ->where('join_date', null)
            ->orWhere('join_date <=', $date)
            ->groupEnd()
            ->groupStart()
            ->where('resign_date', null)
            ->orWhere('resign_date >=', $date)
            ->groupEnd();

        if ($departmentId !== null) {
            $builder->where('department_id', $departmentId);
        }

        $rows = $builder->get()->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Menambahkan filter pencarian, jenis, lingkup, dan tahun pada query.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder query builder
     * @param string                                    $search  kata kunci nama, atau string kosong
     * @param string                                    $type    jenis libur, atau string kosong
     * @param string                                    $scope   `global`, ID departemen, atau string kosong
     * @param int|null                                  $year    tahun kalender, atau null
     */
    private function applyFilters(
        BaseBuilder $builder,
        string $search,
        string $type,
        string $scope,
        ?int $year,
    ): void {
        $keyword = trim($search);

        if ($keyword !== '') {
            $builder->like('h.name', $keyword);
        }

        if (in_array($type, ['national', 'joint_leave', 'company'], true)) {
            $builder->where('h.type', $type);
        }

        if ($scope === 'global') {
            $builder->where('h.department_id', null);
        } elseif (ctype_digit($scope) && (int) $scope > 0) {
            $builder->where('h.department_id', (int) $scope);
        }

        if ($year !== null) {
            $builder
                ->where('h.holiday_date >=', $year . '-01-01')
                ->where('h.holiday_date <=', $year . '-12-31');
        }
    }
}
