<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use RuntimeException;

/**
 * Akses data hasil kalkulasi harian pada tabel `attendance_daily`.
 *
 * Layer: Repository. Penulisan dilakukan dengan membaca baris yang ada lebih
 * dulu di dalam transaksi worker agar baris terkunci atau hasil override manual
 * tidak pernah tertimpa proses otomatis (BUSINESS_RULES bagian 3 butir 1).
 */
final class AttendanceDailyRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menyimpan hasil kalkulasi satu pasangan pegawai-tanggal.
     *
     * Baris yang sudah ada dibaca dengan `FOR UPDATE` agar keputusan
     * "boleh ditimpa atau tidak" tetap konsisten di dalam transaksi worker.
     * Baris dengan `is_locked = 1` atau `is_manual_override = 1` dilewati tanpa
     * diubah.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 3 butir 1 dan bagian 5.
     *
     * @param int                    $employeeId ID pegawai
     * @param string                 $workDate   tanggal kerja `Y-m-d`
     * @param array<string, mixed>   $values     kolom hasil kalkulasi tanpa identitas dan timestamp
     * @param DateTimeImmutable      $now        waktu kalkulasi
     *
     * @return bool true bila baris ditulis, false bila dilewati karena terkunci/override
     *
     * @throws RuntimeException bila pembacaan atau penulisan gagal
     */
    public function save(int $employeeId, string $workDate, array $values, DateTimeImmutable $now): bool
    {
        $existing = $this->findForUpdate($employeeId, $workDate);

        if ($existing !== null && $this->isProtected($existing)) {
            return false;
        }

        if ($existing !== null) {
            $values['updated_at'] = $now->format('Y-m-d H:i:s');
            $this->db->table('attendance_daily')
                ->where('id', (int) $existing['id'])
                ->update($values);

            return true;
        }

        $values['employee_id'] = $employeeId;
        $values['work_date']   = $workDate;
        $values['created_at']  = $now->format('Y-m-d H:i:s');
        $values['updated_at']  = $now->format('Y-m-d H:i:s');

        $this->db->table('attendance_daily')->insert($values);

        return true;
    }

    /**
     * Mengambil satu baris kehadiran berdasarkan pegawai dan tanggal kerja.
     *
     * Dipakai halaman Calculate untuk memeriksa status kunci sebelum override
     * manual dan untuk menyusun nilai lama pada audit log.
     *
     * @param int    $employeeId ID pegawai
     * @param string $workDate   tanggal kerja `Y-m-d`
     *
     * @return array<string, mixed>|null baris `attendance_daily`, atau null bila belum ada
     */
    public function findByEmployeeDate(int $employeeId, string $workDate): ?array
    {
        $row = $this->db->table('attendance_daily')
            ->where('employee_id', $employeeId)
            ->where('work_date', $workDate)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mengambil indikator kehadiran per pegawai-tanggal untuk grid jadwal.
     *
     * Hanya mengambil kolom yang dibutuhkan indikator (status, menit terlambat,
     * menit pulang cepat, tipe exception) agar grid tetap ringan.
     *
     * Aturan bisnis: docs/UI_REPORTS.md bagian 7.3 (indikator jadwal).
     *
     * @param list<int> $employeeIds ID pegawai yang ditampilkan
     * @param string    $startDate   tanggal awal `Y-m-d`
     * @param string    $endDate     tanggal akhir `Y-m-d`
     *
     * @return array<int, array<string, array{status: string, late_minutes: int, early_leave_minutes: int, exception_type_id: ?int}>>
     *     peta `employee_id => work_date => indikator`
     */
    public function findIndicatorsByRange(array $employeeIds, string $startDate, string $endDate): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $rows = $this->db->table('attendance_daily')
            ->select('employee_id, work_date, status, late_minutes, early_leave_minutes, exception_type_id')
            ->whereIn('employee_id', $employeeIds)
            ->where('work_date >=', $startDate)
            ->where('work_date <=', $endDate)
            ->get()
            ->getResultArray();

        $map = [];

        foreach ($rows as $row) {
            $employeeId = (int) $row['employee_id'];
            $workDate   = (string) $row['work_date'];
            $map[$employeeId][$workDate] = [
                'status'              => (string) $row['status'],
                'late_minutes'        => (int) ($row['late_minutes'] ?? 0),
                'early_leave_minutes' => (int) ($row['early_leave_minutes'] ?? 0),
                'exception_type_id'   => $row['exception_type_id'] === null ? null : (int) $row['exception_type_id'],
            ];
        }

        return $map;
    }

    /**
     * Menyimpan koreksi manual pada satu baris kehadiran.
     *
     * Penanda `is_manual_override` diisi oleh service; repository hanya menulis
     * kolom yang diberikan beserta `updated_at`.
     *
     * Aturan bisnis: docs/BUSINESS_RULES.md §5 (override manual).
     *
     * @param int                  $id     ID baris `attendance_daily`
     * @param array<string, mixed> $values kolom koreksi yang sudah tervalidasi
     * @param DateTimeImmutable    $now    waktu koreksi
     */
    public function saveOverride(int $id, array $values, DateTimeImmutable $now): void
    {
        $values['updated_at'] = $now->format('Y-m-d H:i:s');

        $this->db->table('attendance_daily')->where('id', $id)->update($values);
    }

    /**
     * Menghitung baris kehadiran dengan status tertentu pada rentang tanggal.
     *
     * Dipakai aturan penguncian periode: periode tidak boleh dikunci selama
     * masih ada baris `INCOMPLETE` atau `PENDING`.
     *
     * Aturan bisnis: docs/BUSINESS_RULES.md §7.
     *
     * @param string      $start    tanggal awal `Y-m-d`
     * @param string      $end      tanggal akhir `Y-m-d`
     * @param list<string> $statuses daftar status yang dihitung
     *
     * @return int jumlah baris yang cocok
     */
    public function countByStatuses(string $start, string $end, array $statuses): int
    {
        if ($statuses === []) {
            return 0;
        }

        return $this->db->table('attendance_daily')
            ->where('work_date >=', $start)
            ->where('work_date <=', $end)
            ->whereIn('status', $statuses)
            ->countAllResults();
    }

    /**
     * Mengunci seluruh baris kehadiran pada rentang tanggal.
     *
     * @param string            $start tanggal awal `Y-m-d`
     * @param string            $end   tanggal akhir `Y-m-d`
     * @param DateTimeImmutable $now   waktu penguncian
     *
     * @return int jumlah baris yang terpengaruh
     */
    public function lockRange(string $start, string $end, DateTimeImmutable $now): int
    {
        $this->db->table('attendance_daily')
            ->where('work_date >=', $start)
            ->where('work_date <=', $end)
            ->update([
                'is_locked'  => 1,
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);

        return $this->db->affectedRows();
    }

    /**
     * Membuka kunci seluruh baris kehadiran pada rentang tanggal.
     *
     * @param string            $start tanggal awal `Y-m-d`
     * @param string            $end   tanggal akhir `Y-m-d`
     * @param DateTimeImmutable $now   waktu pembukaan kunci
     *
     * @return int jumlah baris yang terpengaruh
     */
    public function unlockRange(string $start, string $end, DateTimeImmutable $now): int
    {
        $this->db->table('attendance_daily')
            ->where('work_date >=', $start)
            ->where('work_date <=', $end)
            ->update([
                'is_locked'  => 0,
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);

        return $this->db->affectedRows();
    }

    /**
     * Mengambil satu halaman baris yang perlu dikoreksi pada suatu periode.
     *
     * Baris yang ditampilkan hanya berstatus `INCOMPLETE` atau `PENDING`
     * sebagaimana daftar koreksi pada halaman Calculate.
     *
     * Aturan bisnis: docs/UI_REPORTS.md §7.3.
     *
     * @param string   $start        tanggal awal `Y-m-d`
     * @param string   $end          tanggal akhir `Y-m-d`
     * @param int|null $departmentId ID departemen, atau null untuk semua
     * @param int      $limit        jumlah baris maksimum
     * @param int      $offset       jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris koreksi terurut tanggal lalu nama
     */
    public function findCorrections(
        string $start,
        string $end,
        ?int $departmentId,
        int $limit,
        int $offset,
    ): array {
        $builder = $this->correctionQuery($start, $end, $departmentId)
            ->select(
                'a.id, a.employee_id, a.work_date, a.status, a.first_in, a.last_out, '
                . 'a.late_minutes, a.early_leave_minutes, a.work_minutes, a.overtime_minutes, '
                . 'a.manual_note, a.is_locked, e.employee_no, e.name AS employee_name, '
                . 'd.name AS department_name, s.code AS shift_code',
                false,
            )
            ->orderBy('a.work_date', 'ASC')
            ->orderBy('e.name', 'ASC')
            ->limit($limit, $offset);

        $rows = $builder->get()->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Menghitung seluruh baris yang perlu dikoreksi pada suatu periode.
     *
     * @param string   $start        tanggal awal `Y-m-d`
     * @param string   $end          tanggal akhir `Y-m-d`
     * @param int|null $departmentId ID departemen, atau null untuk semua
     *
     * @return int jumlah baris `INCOMPLETE`/`PENDING`
     */
    public function countCorrections(string $start, string $end, ?int $departmentId): int
    {
        return $this->correctionQuery($start, $end, $departmentId)->countAllResults();
    }

    /**
     * Mengambil pegawai aktif yang sama sekali tidak punya jadwal pada periode.
     *
     * Peringatan ini mencegah pegawai tanpa jadwal diam-diam terbaca `OFF`
     * pada laporan (UI_REPORTS §7.3).
     *
     * @param string   $start        tanggal awal `Y-m-d`
     * @param string   $end          tanggal akhir `Y-m-d`
     * @param int|null $departmentId ID departemen, atau null untuk semua
     *
     * @return list<array<string, mixed>> baris pegawai beserta departemennya
     */
    public function findEmployeesWithoutSchedule(string $start, string $end, ?int $departmentId): array
    {
        $sql = 'SELECT DISTINCT e.id, e.employee_no, e.name, d.code AS department_code, '
            . 'd.name AS department_name '
            . 'FROM employees e '
            . 'LEFT JOIN departments d ON d.id = e.department_id '
            . 'LEFT JOIN schedules s ON s.employee_id = e.id AND s.work_date BETWEEN ? AND ? '
            . 'WHERE e.status = ? AND s.id IS NULL '
            . 'AND (e.join_date IS NULL OR e.join_date <= ?) '
            . 'AND (e.resign_date IS NULL OR e.resign_date >= ?)';

        $params = [$start, $end, 'active', $end, $start];

        if ($departmentId !== null && $departmentId > 0) {
            $sql .= ' AND e.department_id = ?';
            $params[] = $departmentId;
        }

        $sql .= ' ORDER BY d.name ASC, e.name ASC';

        $query = $this->db->query($sql, $params);

        if ($query === false) {
            throw new RuntimeException('Gagal mengambil pegawai tanpa jadwal.');
        }

        return array_map(
            static fn (array $row): array => (array) $row,
            $query->getResultArray(),
        );
    }

    /**
     * Menyusun query dasar daftar koreksi beserta relasi pegawai dan shift.
     *
     * @param string   $start        tanggal awal `Y-m-d`
     * @param string   $end          tanggal akhir `Y-m-d`
     * @param int|null $departmentId ID departemen, atau null untuk semua
     *
     * @return BaseBuilder<BaseConnection<mixed, mixed>> query dasar
     */
    private function correctionQuery(string $start, string $end, ?int $departmentId): BaseBuilder
    {
        $builder = $this->db->table('attendance_daily a')
            ->join('employees e', 'e.id = a.employee_id')
            ->join('departments d', 'd.id = e.department_id', 'left')
            ->join('shifts s', 's.id = a.shift_id', 'left')
            ->whereIn('a.status', ['INCOMPLETE', 'PENDING'])
            ->where('a.work_date >=', $start)
            ->where('a.work_date <=', $end);

        if ($departmentId !== null && $departmentId > 0) {
            $builder->where('e.department_id', $departmentId);
        }

        return $builder;
    }

    /**
     * Membaca baris hasil kalkulasi yang sudah ada dan mengunci barisnya.
     *
     * @param int    $employeeId ID pegawai
     * @param string $workDate   tanggal kerja `Y-m-d`
     *
     * @return array<string, mixed>|null baris `id`, `is_locked`, `is_manual_override`, atau null
     *
     * @throws RuntimeException bila query gagal
     */
    private function findForUpdate(int $employeeId, string $workDate): ?array
    {
        $query = $this->db->query(
            'SELECT id, is_locked, is_manual_override FROM attendance_daily '
            . 'WHERE employee_id = ? AND work_date = ? FOR UPDATE',
            [$employeeId, $workDate],
        );

        if ($query === false) {
            throw new RuntimeException('Gagal membaca baris attendance_daily.');
        }

        $row = $query->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Memeriksa apakah baris dilindungi dari proses otomatis.
     *
     * @param array<string, mixed> $row baris hasil `findForUpdate()`
     *
     * @return bool true bila baris terkunci atau hasil override manual
     */
    private function isProtected(array $row): bool
    {
        return (int) $row['is_locked'] === 1 || (int) $row['is_manual_override'] === 1;
    }
}
