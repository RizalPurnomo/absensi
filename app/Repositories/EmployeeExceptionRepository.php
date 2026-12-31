<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Akses data pengajuan exception pegawai beserta relasi pegawai, departemen,
 * dan jenis exception.
 *
 * Layer: Repository. Seluruh query memakai Query Builder ter-bind. Service di
 * atasnya mengurus validasi tanggal/jam, tumpang tindih dengan exception
 * approved, pembatasan departemen supervisor, dan antrian hitung ulang.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5 dan docs/DATABASE.md.
 */
final class EmployeeExceptionRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah pengajuan exception yang cocok dengan filter.
     *
     * @param string   $search         kata kunci nomor pegawai, nama, atau alasan
     * @param int      $typeId         ID jenis exception, atau 0 untuk semua
     * @param string   $status         status pengajuan, atau string kosong untuk semua
     * @param int|null $departmentId   ID departemen, atau null untuk semua
     *
     * @return int jumlah pengajuan
     */
    public function countAll(string $search, int $typeId, string $status, ?int $departmentId): int
    {
        $builder = $this->baseQuery();
        $this->applyFilters($builder, $search, $typeId, $status, $departmentId);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman pengajuan exception terbaru lebih dahulu.
     *
     * @param string   $search       kata kunci nomor pegawai, nama, atau alasan
     * @param int      $typeId       ID jenis exception, atau 0 untuk semua
     * @param string   $status       status pengajuan, atau string kosong
     * @param int|null $departmentId ID departemen, atau null untuk semua
     * @param int      $limit        jumlah baris maksimum
     * @param int      $offset       jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris pengajuan
     */
    public function findPage(
        string $search,
        int $typeId,
        string $status,
        ?int $departmentId,
        int $limit,
        int $offset,
    ): array {
        $builder = $this->baseQuery();
        $this->applyFilters($builder, $search, $typeId, $status, $departmentId);

        $rows = $builder
            ->orderBy('x.start_date', 'DESC')
            ->orderBy('x.id', 'DESC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mencari satu pengajuan exception berdasarkan ID.
     *
     * @param int $id ID pengajuan
     *
     * @return array<string, mixed>|null baris pengajuan, atau null bila tidak ada
     */
    public function findById(int $id): ?array
    {
        $row = $this->baseQuery()
            ->where('x.id', $id)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mencari satu pengajuan berdasarkan sumber eksternal dan ID eksternalnya.
     *
     * Dipakai idempotensi cuti ecuti (`source = 'ecuti'`, `external_id`).
     *
     * @param string $source     penanda sumber, misalnya `ecuti`
     * @param string $externalId ID pengajuan di sistem eksternal
     *
     * @return array<string, mixed>|null baris pengajuan, atau null bila tidak ada
     */
    public function findBySourceExternal(string $source, string $externalId): ?array
    {
        $row = $this->db->table('employee_exceptions x')
            ->select(
                'x.id, x.employee_id, x.exception_type_id, x.start_date, x.end_date, '
                . 'x.start_time, x.end_time, x.reason, x.status, x.source, x.external_id, '
                . 't.code AS type_code',
                false,
            )
            ->join('exception_types t', 't.id = x.exception_type_id')
            ->where('x.source', $source)
            ->where('x.external_id', $externalId)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mencari ID pegawai berdasarkan nomor pegawai yang dipakai ecuti.
     *
     * @param string $employeeNo nilai `employees.employee_no`
     *
     * @return int|null ID pegawai, atau null bila tidak ditemukan
     */
    public function findEmployeeIdByNo(string $employeeNo): ?int
    {
        $row = $this->db->table('employees')
            ->select('id')
            ->where('employee_no', $employeeNo)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (int) $row['id'];
    }

    /**
     * Mencari ID jenis exception aktif berdasarkan kodenya.
     *
     * @param string $code nilai `exception_types.code`
     *
     * @return int|null ID jenis aktif, atau null bila tidak ditemukan
     */
    public function findActiveTypeIdByCode(string $code): ?int
    {
        $row = $this->db->table('exception_types')
            ->select('id')
            ->where('code', $code)
            ->where('is_active', 1)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (int) $row['id'];
    }

    /**
     * Mengambil ID departemen pegawai untuk validasi wewenang supervisor.
     *
     * @param int $employeeId ID pegawai
     *
     * @return int|null ID departemen, atau null bila pegawai tidak ada
     */
    public function findEmployeeDepartment(int $employeeId): ?int
    {
        $row = $this->db->table('employees')
            ->select('department_id')
            ->where('id', $employeeId)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (int) $row['department_id'];
    }

    /**
     * Memeriksa apakah jenis exception ada dan (bila diminta) masih aktif.
     *
     * @param int  $typeId     ID jenis exception
     * @param bool $activeOnly true untuk mewajibkan status aktif
     *
     * @return bool true bila jenis exception memenuhi syarat
     */
    public function typeExists(int $typeId, bool $activeOnly = false): bool
    {
        $builder = $this->db->table('exception_types')->where('id', $typeId);

        if ($activeOnly) {
            $builder->where('is_active', 1);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * Mengambil pilihan pegawai aktif untuk form pengajuan.
     *
     * @param int|null $departmentId     ID departemen, atau null untuk semua
     * @param int|null $includeEmployeeId ID pegawai yang tetap ditampilkan walau nonaktif
     *
     * @return list<array<string, mixed>> pilihan pegawai
     */
    public function findEmployeeOptions(?int $departmentId, ?int $includeEmployeeId = null): array
    {
        $builder = $this->db->table('employees e')
            ->select('e.id, e.employee_no, e.name, e.department_id, d.name AS department_name')
            ->join('departments d', 'd.id = e.department_id', 'left')
            ->groupStart()
            ->where('e.status', 'active');

        if ($includeEmployeeId !== null) {
            $builder->orWhere('e.id', $includeEmployeeId);
        }

        $builder->groupEnd();

        if ($departmentId !== null) {
            $builder->where('e.department_id', $departmentId);
        }

        $rows = $builder
            ->orderBy('e.name', 'ASC')
            ->orderBy('e.employee_no', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil pilihan jenis exception aktif untuk form pengajuan.
     *
     * @param int|null $includeTypeId ID jenis yang tetap ditampilkan walau nonaktif
     *
     * @return list<array<string, mixed>> pilihan jenis exception
     */
    public function findTypeOptions(?int $includeTypeId = null): array
    {
        $builder = $this->db->table('exception_types')
            ->select('id, code, name')
            ->groupStart()
            ->where('is_active', 1);

        if ($includeTypeId !== null) {
            $builder->orWhere('id', $includeTypeId);
        }

        $builder->groupEnd();

        $rows = $builder
            ->orderBy('name', 'ASC')
            ->orderBy('code', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil pilihan departemen untuk filter daftar.
     *
     * @return list<array<string, mixed>> pilihan departemen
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
     * Mengambil exception approved yang mencakup satu tanggal kerja.
     *
     * Baris seharian memiliki `start_time` dan `end_time` NULL; baris parsial
     * memiliki keduanya terisi. Pemilihan prioritas seharian versus parsial
     * dilakukan `DayContextBuilder`.
     *
     * @param int    $employeeId ID pegawai
     * @param string $date       tanggal kerja format `Y-m-d`
     *
     * @return list<array<string, mixed>> kolom `id`, `exception_type_id`, `start_time`, `end_time`
     */
    public function findApprovedForDate(int $employeeId, string $date): array
    {
        $rows = $this->db->table('employee_exceptions')
            ->select('id, exception_type_id, start_time, end_time')
            ->where('employee_id', $employeeId)
            ->where('status', 'approved')
            ->where('start_date <=', $date)
            ->where('end_date >=', $date)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil exception approved lain yang tanggalnya beririsan.
     *
     * Query hanya menyaring irisan tanggal; irisan jam untuk pengajuan parsial
     * diperiksa service karena melibatkan aturan seharian versus parsial.
     *
     * @param int      $employeeId ID pegawai
     * @param string   $startDate  tanggal mulai pengajuan `Y-m-d`
     * @param string   $endDate    tanggal selesai pengajuan `Y-m-d`
     * @param int|null $excludeId  ID pengajuan yang sedang diubah, atau null
     *
     * @return list<array<string, mixed>> baris exception approved yang beririsan tanggal
     */
    public function findApprovedOverlaps(
        int $employeeId,
        string $startDate,
        string $endDate,
        ?int $excludeId = null,
    ): array {
        $builder = $this->db->table('employee_exceptions')
            ->select('id, start_date, end_date, start_time, end_time')
            ->where('employee_id', $employeeId)
            ->where('status', 'approved')
            ->where('start_date <=', $endDate)
            ->where('end_date >=', $startDate);

        if ($excludeId !== null) {
            $builder->where('id !=', $excludeId);
        }

        $rows = $builder->get()->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Menyimpan pengajuan exception baru.
     *
     * @param array<string, mixed> $data kolom yang sudah tervalidasi
     *
     * @return int ID pengajuan baru
     */
    public function insert(array $data): int
    {
        $this->db->table('employee_exceptions')->insert($data);

        return (int) $this->db->insertID();
    }

    /**
     * Memperbarui isi pengajuan exception tanpa mengubah status approval.
     *
     * @param int                  $id   ID pengajuan
     * @param array<string, mixed> $data kolom yang diubah
     */
    public function update(int $id, array $data): void
    {
        $this->db->table('employee_exceptions')->where('id', $id)->update($data);
    }

    /**
     * Mengubah status pengajuan beserta pencatat approval.
     *
     * @param int         $id         ID pengajuan
     * @param string      $status     `approved` atau `rejected`
     * @param int|null    $approvedBy ID pengguna yang menyetujui, atau null saat ditolak
     * @param string|null $approvedAt waktu approval, atau null saat ditolak
     * @param string      $updatedAt  waktu perubahan
     */
    public function updateStatus(
        int $id,
        string $status,
        ?int $approvedBy,
        ?string $approvedAt,
        string $updatedAt,
    ): void {
        $this->db->table('employee_exceptions')->where('id', $id)->update([
            'status'      => $status,
            'approved_by' => $approvedBy,
            'approved_at' => $approvedAt,
            'updated_at'  => $updatedAt,
        ]);
    }

    /**
     * Menghapus satu pengajuan exception.
     *
     * @param int $id ID pengajuan
     */
    public function delete(int $id): void
    {
        $this->db->table('employee_exceptions')->where('id', $id)->delete();
    }

    /**
     * Menyusun query dasar daftar/detail pengajuan beserta relasinya.
     *
     * @return BaseBuilder<BaseConnection<mixed, mixed>> query builder terpilih
     */
    private function baseQuery(): BaseBuilder
    {
        return $this->db->table('employee_exceptions x')
            ->select(
                'x.id, x.employee_id, x.exception_type_id, x.start_date, x.end_date, '
                . 'x.start_time, x.end_time, x.reason, x.attachment_path, x.status, '
                . 'x.approved_by, x.approved_at, x.created_at, x.updated_at, '
                . 'e.employee_no, e.name AS employee_name, e.department_id, '
                . 'd.name AS department_name, t.code AS type_code, t.name AS type_name, '
                . 'u.name AS approver_name',
                false,
            )
            ->join('employees e', 'e.id = x.employee_id')
            ->join('departments d', 'd.id = e.department_id', 'left')
            ->join('exception_types t', 't.id = x.exception_type_id')
            ->join('users u', 'u.id = x.approved_by', 'left');
    }

    /**
     * Menambahkan filter pencarian, jenis, status, dan departemen.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder      query builder
     * @param string                                    $search       kata kunci, atau string kosong
     * @param int                                       $typeId       ID jenis, atau 0
     * @param string                                    $status       status, atau string kosong
     * @param int|null                                  $departmentId ID departemen, atau null
     */
    private function applyFilters(
        BaseBuilder $builder,
        string $search,
        int $typeId,
        string $status,
        ?int $departmentId,
    ): void {
        $keyword = trim($search);

        if ($keyword !== '') {
            $builder->groupStart()
                ->like('e.employee_no', $keyword)
                ->orLike('e.name', $keyword)
                ->orLike('x.reason', $keyword)
                ->groupEnd();
        }

        if ($typeId > 0) {
            $builder->where('x.exception_type_id', $typeId);
        }

        if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $builder->where('x.status', $status);
        }

        if ($departmentId !== null) {
            $builder->where('e.department_id', $departmentId);
        }
    }
}
