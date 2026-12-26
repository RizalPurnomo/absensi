<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Akses data jadwal harian pegawai, pilihan pegawai/shift, dan penulisan
 * batch ke tabel `schedules`.
 *
 * Layer: Repository. Seluruh query memakai Query Builder ter-bind. Service di
 * atasnya mengurus validasi tanggal/pegawai/shift, pembatasan departemen,
 * penentuan sel yang berubah, dan antrian hitung ulang.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-1 dan docs/DATABASE.md.
 */
final class ScheduleRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Mengambil departemen untuk filter grid dan pilihan penugasan massal.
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
     * Mengambil shift aktif untuk pilihan pada form penugasan.
     *
     * @return list<array<string, mixed>> baris `id`, `code`, `name`, `color`, `default_days`, `start_time`, `end_time`
     */
    public function findActiveShiftOptions(): array
    {
        $rows = $this->db->table('shifts')
            ->select('id, code, name, color, default_days, start_time, end_time, is_overnight')
            ->where('is_active', 1)
            ->orderBy('start_time', 'ASC')
            ->orderBy('code', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Memeriksa apakah shift ada dan (bila diminta) masih aktif.
     *
     * @param int  $shiftId    ID shift
     * @param bool $activeOnly true untuk mewajibkan status aktif
     *
     * @return bool true bila shift memenuhi syarat
     */
    public function shiftExists(int $shiftId, bool $activeOnly = false): bool
    {
        $builder = $this->db->table('shifts')->where('id', $shiftId);

        if ($activeOnly) {
            $builder->where('is_active', 1);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * Mengambil pegawai aktif untuk pilihan form penugasan.
     *
     * @param int|null $departmentId ID departemen, atau null untuk semua
     *
     * @return list<array<string, mixed>> baris `id`, `employee_no`, `name`, departemen
     */
    public function findEmployeeOptions(?int $departmentId): array
    {
        $builder = $this->db->table('employees e')
            ->select(
                'e.id, e.employee_no, e.name, e.department_id, '
                . 'd.code AS department_code, d.name AS department_name',
                false,
            )
            ->join('departments d', 'd.id = e.department_id', 'left')
            ->where('e.status', 'active');

        $this->applyDepartmentFilter($builder, $departmentId);

        $rows = $builder
            ->orderBy('d.name', 'ASC')
            ->orderBy('e.name', 'ASC')
            ->orderBy('e.employee_no', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil pegawai aktif yang masa kerjanya beririsan dengan satu bulan.
     *
     * Pegawai yang baru masuk setelah akhir bulan atau sudah resign sebelum
     * awal bulan tidak ditampilkan karena tidak memiliki hari kerja pada grid.
     *
     * @param int|null $departmentId ID departemen, atau null untuk semua
     * @param string   $monthStart   tanggal pertama bulan format `Y-m-d`
     * @param string   $monthEnd     tanggal terakhir bulan format `Y-m-d`
     *
     * @return list<array<string, mixed>> baris pegawai terurut departemen lalu nama
     */
    public function findEmployeesForGrid(?int $departmentId, string $monthStart, string $monthEnd): array
    {
        $builder = $this->db->table('employees e')
            ->select(
                'e.id, e.employee_no, e.name, e.department_id, '
                . 'd.code AS department_code, d.name AS department_name',
                false,
            )
            ->join('departments d', 'd.id = e.department_id', 'left')
            ->where('e.status', 'active')
            ->groupStart()
            ->where('e.join_date', null)
            ->orWhere('e.join_date <=', $monthEnd)
            ->groupEnd()
            ->groupStart()
            ->where('e.resign_date', null)
            ->orWhere('e.resign_date >=', $monthStart)
            ->groupEnd();

        $this->applyDepartmentFilter($builder, $departmentId);

        $rows = $builder
            ->orderBy('d.name', 'ASC')
            ->orderBy('e.name', 'ASC')
            ->orderBy('e.employee_no', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil status dan departemen beberapa pegawai sekaligus.
     *
     * @param list<int> $employeeIds ID pegawai yang diperiksa
     *
     * @return array<int, array{id: int, department_id: int, status: string}> peta ID ke status
     */
    public function findEmployeeStates(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $rows = $this->db->table('employees')
            ->select('id, department_id, status')
            ->whereIn('id', $employeeIds)
            ->get()
            ->getResultArray();

        $states = [];

        foreach ($rows as $row) {
            $states[(int) $row['id']] = [
                'id'            => (int) $row['id'],
                'department_id' => (int) $row['department_id'],
                'status'        => (string) $row['status'],
            ];
        }

        return $states;
    }

    /**
     * Mengambil jadwal pada rentang tanggal untuk sekumpulan pegawai.
     *
     * Kode shift ikut diambil agar grid dapat menampilkan shift nonaktif yang
     * masih tersimpan pada jadwal lama.
     *
     * @param list<int> $employeeIds ID pegawai
     * @param string    $startDate   tanggal awal format `Y-m-d`
     * @param string    $endDate     tanggal akhir format `Y-m-d`
     *
     * @return list<array<string, mixed>> baris jadwal beserta `shift_code`
     */
    public function findScheduleRange(array $employeeIds, string $startDate, string $endDate): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $rows = $this->db->table('schedules s')
            ->select(
                's.employee_id, s.work_date, s.shift_id, s.override_holiday, '
                . 's.source, sh.code AS shift_code, sh.color AS shift_color',
                false,
            )
            ->join('shifts sh', 'sh.id = s.shift_id', 'left')
            ->whereIn('s.employee_id', $employeeIds)
            ->where('s.work_date >=', $startDate)
            ->where('s.work_date <=', $endDate)
            ->orderBy('s.employee_id', 'ASC')
            ->orderBy('s.work_date', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil jadwal satu pegawai pada rentang tanggal beserta seluruh aturan shift.
     *
     * Dipakai `DayContextBuilder` untuk merakit window tap tiga hari berurutan:
     * tanggal kerja, sehari sebelum, dan sehari sesudah agar tap shift lintas
     * hari dapat diklaim tanggal yang benar.
     *
     * @param int    $employeeId ID pegawai
     * @param string $startDate  tanggal awal format `Y-m-d`
     * @param string $endDate    tanggal akhir format `Y-m-d`
     *
     * @return list<array<string, mixed>> baris jadwal dan kolom shift yang diperlukan kalkulasi
     */
    public function findForCalculation(int $employeeId, string $startDate, string $endDate): array
    {
        $rows = $this->db->table('schedules s')
            ->select(
                's.work_date, s.shift_id, s.override_holiday, '
                . 'sh.start_time, sh.end_time, sh.is_overnight, '
                . 'sh.checkin_open_before_min, sh.checkout_close_after_min, '
                . 'sh.late_tolerance_min, sh.early_leave_tolerance_min, '
                . 'sh.break_start, sh.break_duration_min, sh.min_work_min, '
                . 'sh.overtime_min_min, sh.overtime_step_min',
                false,
            )
            ->join('shifts sh', 'sh.id = s.shift_id', 'left')
            ->where('s.employee_id', $employeeId)
            ->where('s.work_date >=', $startDate)
            ->where('s.work_date <=', $endDate)
            ->orderBy('s.work_date', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Menyimpan banyak jadwal dengan upsert pada unique key (employee_id, work_date).
     *
     * `created_at` tidak ikut diperbarui agar baris lama mempertahankan waktu
     * pembuatannya, sedangkan `updated_at` selalu mencerminkan perubahan
     * terakhir.
     *
     * @param list<array<string, mixed>> $rows baris jadwal lengkap
     */
    public function upsertBatch(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $this->db->table('schedules')
            ->updateFields('shift_id, override_holiday, source, updated_at')
            ->upsertBatch($rows, null, 100);
    }

    /**
     * Membatasi query pegawai pada satu departemen bila diminta.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder      query pegawai
     * @param int|null                                  $departmentId ID departemen, atau null
     */
    private function applyDepartmentFilter(BaseBuilder $builder, ?int $departmentId): void
    {
        if ($departmentId !== null) {
            $builder->where('e.department_id', $departmentId);
        }
    }
}
