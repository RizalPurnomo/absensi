<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Akses data pegawai beserta relasi departemennya.
 *
 * Layer: Repository. Seluruh query memakai Query Builder ter-bind. Service di
 * atasnya mengurus keunikan nomor pegawai/PIN, validasi departemen, status,
 * dan impor CSV.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-2 dan docs/DATABASE.md.
 */
final class EmployeeRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah pegawai yang cocok dengan pencarian dan filter.
     *
     * @param string       $search       kata kunci nomor pegawai, PIN, NIK, atau nama
     * @param string       $status       `active`, `inactive`, atau string kosong untuk semua
     * @param int          $departmentId ID departemen, atau 0 untuk semua
     * @param list<int>    $employeeIds  daftar ID pegawai, atau kosong untuk semua
     * @param list<string> $employeeNos  daftar nomor pegawai, atau kosong untuk semua
     *
     * @return int jumlah pegawai
     */
    public function countAll(string $search, string $status, int $departmentId, array $employeeIds = [], array $employeeNos = []): int
    {
        $builder = $this->db->table('employees e')
            ->join('departments d', 'd.id = e.department_id', 'left');
        $this->applyFilters($builder, $search, $status, $departmentId, $employeeIds, $employeeNos);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman pegawai beserta kode dan nama departemen.
     *
     * @param string       $search       kata kunci, atau string kosong
     * @param string       $status       `active`, `inactive`, atau string kosong
     * @param int          $departmentId ID departemen, atau 0 untuk semua
     * @param int          $limit        jumlah baris maksimum
     * @param int          $offset       jumlah baris yang dilewati
     * @param list<int>    $employeeIds  daftar ID pegawai, atau kosong untuk semua
     * @param list<string> $employeeNos  daftar nomor pegawai, atau kosong untuk semua
     *
     * @return list<array<string, mixed>> baris pegawai terurut berdasarkan nama
     */
    public function findPage(
        string $search,
        string $status,
        int $departmentId,
        int $limit,
        int $offset,
        array $employeeIds = [],
        array $employeeNos = [],
    ): array {
        $builder = $this->db->table('employees e')
            ->select(
                'e.id, e.employee_no, e.pin, e.nik, e.name, e.department_id, '
                . 'e.position, e.join_date, e.resign_date, e.status, '
                . 'e.created_at, e.updated_at, d.code AS department_code, d.name AS department_name',
                false,
            )
            ->join('departments d', 'd.id = e.department_id', 'left');

        $this->applyFilters($builder, $search, $status, $departmentId, $employeeIds, $employeeNos);

        $rows = $builder
            ->orderBy('e.name', 'ASC')
            ->orderBy('e.employee_no', 'ASC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mencari satu pegawai berdasarkan ID.
     *
     * @param int $id ID pegawai
     *
     * @return array<string, mixed>|null baris pegawai, atau null bila tidak ada
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->table('employees')
            ->select(
                'id, employee_no, pin, nik, name, device_name, department_id, position, '
                . 'join_date, resign_date, status, created_at, updated_at',
            )
            ->where('id', $id)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mengambil pegawai untuk pilihan pemetaan PIN mesin.
     *
     * PIN dan status ikut ditampilkan agar admin dapat membedakan pegawai yang
     * nomornya mirip dan melihat pegawai nonaktif sebelum memilih.
     *
     * @return list<array<string, mixed>> baris `id`, `employee_no`, `pin`, `name`, `status`
     */
    public function findPinOptions(): array
    {
        $rows = $this->db->table('employees')
            ->select('id, employee_no, pin, name, status')
            ->orderBy('name', 'ASC')
            ->orderBy('employee_no', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mencari ID pegawai berdasarkan PIN mesin.
     *
     * @param string $pin PIN mesin yang sudah tersimpan
     *
     * @return int|null ID pegawai, atau null bila PIN belum dipakai
     */
    public function findIdByPin(string $pin): ?int
    {
        $row = $this->db->table('employees')
            ->select('id')
            ->where('pin', $pin)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (int) $row['id'];
    }

    /**
     * Mengambil ID dan PIN pegawai berdasarkan daftar nomor pegawai.
     *
     * Dipakai endpoint baca API agar klien kepegawaian bisa memfilter dengan
     * `employee_no` (kunci bisnis lintas aplikasi) tanpa mengetahui ID/PIN internal.
     * Jika ada `employee_no` yang tidak ditemukan, metode ini mengembalikan nama-nama
     * yang hilang agar pemanggil dapat memberi error 422 yang jelas.
     *
     * @param list<string> $employeeNos daftar nomor pegawai unik
     *
     * @return array{ids: list<int>, pins: list<string>, missing: list<string>} hasil resolusi
     */
    public function resolveByEmployeeNos(array $employeeNos): array
    {
        if ($employeeNos === []) {
            return ['ids' => [], 'pins' => [], 'missing' => []];
        }

        $rows = $this->db->table('employees')
            ->select('id, employee_no, pin')
            ->whereIn('employee_no', $employeeNos)
            ->get()
            ->getResultArray();

        $ids   = [];
        $pins  = [];
        $found = [];

        foreach ($rows as $row) {
            $ids[]           = (int) $row['id'];
            $pins[]          = (string) $row['pin'];
            $found[(string) $row['employee_no']] = true;
        }

        $missing = array_values(array_filter(
            $employeeNos,
            static fn (string $no): bool => ! isset($found[$no]),
        ));

        return [
            'ids'     => array_values(array_unique($ids)),
            'pins'    => array_values(array_unique($pins)),
            'missing' => $missing,
        ];
    }

    /**
     * Mengambil ID seluruh pegawai berstatus aktif.
     *
     * Dipakai `attendance:nightly` untuk meng-enqueue pasangan H-1 dan hari ini.
     * Penyaringan tanggal masuk/keluar tetap dilakukan `DayContextBuilder`
     * sehingga pegawai yang belum masuk atau sudah resign tidak dibuatkan baris.
     *
     * @return list<int> ID pegawai aktif terurut naik
     */
    public function findActiveIds(): array
    {
        $rows = $this->db->table('employees')
            ->select('id')
            ->where('status', 'active')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Mengambil pegawai aktif yang masa kerjanya beririsan dengan periode.
     *
     * Dipakai enqueue manual pada halaman Calculate. Penyaringan tanggal
     * masuk/keluar per hari tetap dilakukan pemanggil agar pasangan yang
     * diantrikan tidak berada di luar masa kerja pegawai.
     *
     * Aturan bisnis: docs/BUSINESS_RULES.md §5 (pegawai nonaktif dan masa kerja).
     *
     * @param int|null $departmentId ID departemen, atau null untuk semua
     * @param string   $start        tanggal awal periode `Y-m-d`
     * @param string   $end          tanggal akhir periode `Y-m-d`
     *
     * @return list<array{id: int, join_date: string|null, resign_date: string|null}> pegawai aktif
     */
    public function findActiveForPeriod(?int $departmentId, string $start, string $end): array
    {
        $builder = $this->db->table('employees')
            ->select('id, join_date, resign_date')
            ->where('status', 'active')
            ->groupStart()
                ->where('join_date IS NULL', null, false)
                ->orWhere('join_date <=', $end)
            ->groupEnd()
            ->groupStart()
                ->where('resign_date IS NULL', null, false)
                ->orWhere('resign_date >=', $start)
            ->groupEnd()
            ->orderBy('id', 'ASC');

        if ($departmentId !== null && $departmentId > 0) {
            $builder->where('department_id', $departmentId);
        }

        $rows = $builder->get()->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'id'          => (int) $row['id'],
                'join_date'   => $row['join_date'] === null ? null : (string) $row['join_date'],
                'resign_date' => $row['resign_date'] === null ? null : (string) $row['resign_date'],
            ],
            $rows,
        );
    }

    /**
     * Mengambil pegawai untuk pilihan filter laporan.
     *
     * Seluruh status pegawai disertakan agar laporan historis tetap dapat
     * disaring untuk pegawai yang sudah nonaktif atau resign. Bila
     * `$departmentId` diisi `0`, hasil sengaja kosong sehingga supervisor tanpa
     * departemen tidak menerima daftar pegawai mana pun.
     *
     * Aturan bisnis: docs/UI_REPORTS.md bagian 7.2 dan 7.4.
     *
     * @param int|null $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     *
     * @return list<array<string, mixed>> baris `id`, `employee_no`, `name` terurut nama
     */
    public function findOptions(?int $departmentId): array
    {
        $builder = $this->db->table('employees')
            ->select('id, employee_no, name')
            ->orderBy('name', 'ASC')
            ->orderBy('employee_no', 'ASC');

        if ($departmentId !== null) {
            $builder->where('department_id', $departmentId);
        }

        $rows = $builder->get()->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil departemen untuk pilihan pada form pegawai.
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
     * Mencari ID departemen berdasarkan kode untuk impor CSV.
     *
     * @param string $code kode departemen
     *
     * @return int|null ID departemen, atau null bila kode tidak dikenal
     */
    public function findDepartmentIdByCode(string $code): ?int
    {
        $row = $this->db->table('departments')
            ->select('id')
            ->where('code', $code)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (int) $row['id'];
    }

    /**
     * Memeriksa apakah nomor pegawai sudah dipakai.
     *
     * @param string   $employeeNo nomor pegawai yang diperiksa
     * @param int|null $excludeId  ID pegawai yang sedang diubah, atau null
     *
     * @return bool true bila nomor sudah dipakai
     */
    public function employeeNoExists(string $employeeNo, ?int $excludeId = null): bool
    {
        $builder = $this->db->table('employees')->where('employee_no', $employeeNo);

        if ($excludeId !== null) {
            $builder->where('id !=', $excludeId);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * Memeriksa apakah PIN sudah dipakai.
     *
     * @param string   $pin       PIN yang diperiksa
     * @param int|null $excludeId ID pegawai yang sedang diubah, atau null
     *
     * @return bool true bila PIN sudah dipakai
     */
    public function pinExists(string $pin, ?int $excludeId = null): bool
    {
        $builder = $this->db->table('employees')->where('pin', $pin);

        if ($excludeId !== null) {
            $builder->where('id !=', $excludeId);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * Menyimpan pegawai baru.
     *
     * @param array<string, mixed> $data kolom pegawai yang sudah tervalidasi
     *
     * @return int ID pegawai baru
     */
    public function insert(array $data): int
    {
        $this->db->table('employees')->insert($data);

        return (int) $this->db->insertID();
    }

    /**
     * Memperbarui satu pegawai.
     *
     * @param int                  $id   ID pegawai
     * @param array<string, mixed> $data kolom yang diubah
     */
    public function update(int $id, array $data): void
    {
        $this->db->table('employees')->where('id', $id)->update($data);
    }

    /**
     * Mengubah status aktif pegawai tanpa menghapus barisnya.
     *
     * @param int    $id        ID pegawai
     * @param string $status    `active` atau `inactive`
     * @param string $updatedAt waktu perubahan format `Y-m-d H:i:s`
     */
    public function setStatus(int $id, string $status, string $updatedAt): void
    {
        $this->db->table('employees')->where('id', $id)->update([
            'status'     => $status,
            'updated_at' => $updatedAt,
        ]);
    }

    /**
     * Menambahkan filter pencarian, status, departemen, dan identitas pegawai pada query.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder      query builder
     * @param string                                    $search       kata kunci, atau string kosong
     * @param string                                    $status       `active`, `inactive`, atau string kosong
     * @param int                                       $departmentId ID departemen, atau 0 untuk semua
     * @param list<int>                                 $employeeIds  daftar ID pegawai, atau kosong
     * @param list<string>                              $employeeNos  daftar nomor pegawai, atau kosong
     */
    private function applyFilters(
        BaseBuilder $builder,
        string $search,
        string $status,
        int $departmentId,
        array $employeeIds = [],
        array $employeeNos = [],
    ): void {
        $keyword = trim($search);

        if ($keyword !== '') {
            $builder->groupStart()
                ->like('e.employee_no', $keyword)
                ->orLike('e.pin', $keyword)
                ->orLike('e.nik', $keyword)
                ->orLike('e.name', $keyword)
                ->orLike('d.code', $keyword)
                ->orLike('d.name', $keyword)
                ->groupEnd();
        }

        if (in_array($status, ['active', 'inactive'], true)) {
            $builder->where('e.status', $status);
        }

        if ($departmentId > 0) {
            $builder->where('e.department_id', $departmentId);
        }

        if ($employeeIds !== []) {
            $builder->whereIn('e.id', $employeeIds);
        }

        if ($employeeNos !== []) {
            $builder->whereIn('e.employee_no', $employeeNos);
        }
    }
}
