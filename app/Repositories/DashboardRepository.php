<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Domain\Attendance\AttendanceStatus;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * Akses data agregat untuk kartu dashboard.
 *
 * Layer: Repository. Seluruh hitungan dilakukan dengan agregasi SQL agar
 * halaman tidak memuat ribuan baris ke memori. Filter departemen diterapkan
 * di sini supaya pembatasan supervisor tidak bergantung pada tampilan.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.2 dan 7.3, serta
 * docs/PRD.md FR-DEV-3.
 */
final class DashboardRepository
{
    /** Format waktu database yang dipakai aplikasi. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah device online dan offline.
     *
     * Device dianggap online bila `last_seen_at` tidak kosong dan tidak lebih
     * awal dari ambang waktu. Seluruh device dihitung tanpa memandang status
     * siklus hidupnya karena PRD mendefinisikan online murni dari waktu
     * terakhir mesin menghubungi server.
     *
     * Aturan bisnis: PRD FR-DEV-3 (online bila ≤ 5 menit terakhir).
     *
     * @param DateTimeImmutable $onlineSince batas waktu paling awal agar dianggap online
     *
     * @return array{online: int, offline: int} jumlah device per status kehadiran
     */
    public function countDevicePresence(DateTimeImmutable $onlineSince): array
    {
        $since  = $onlineSince->format(self::DATETIME_FORMAT);
        $online = $this->db->table('devices')
            ->where('last_seen_at >=', $since)
            ->countAllResults();
        $total  = $this->db->table('devices')->countAllResults();

        return [
            'online'  => $online,
            'offline' => max(0, $total - $online),
        ];
    }

    /**
     * Menghitung kartu kehadiran pada satu tanggal kerja.
     *
     * Baris `INCOMPLETE` tidak dihitung pada kartu mana pun karena dashboard
     * hanya meminta hadir, terlambat, alpha, dan pending. Jumlah terlambat
     * mengikuti Summary Report: setiap baris dengan `late_minutes > 0`.
     *
     * @param string   $workDate     tanggal kerja `Y-m-d`
     * @param int|null $departmentId ID departemen, null untuk semua, atau 0 untuk tidak ada
     *
     * @return array{present: int, late: int, absent: int, pending: int} jumlah per metrik
     */
    public function countTodayAttendance(string $workDate, ?int $departmentId): array
    {
        $builder = $this->db->table('attendance_daily a')
            ->select($this->attendanceMetrics(), false)
            ->where('a.work_date', $workDate);

        $this->applyDepartmentFilter($builder, $departmentId);

        $row = $builder->get()->getRowArray();

        return [
            'present' => $row === null ? 0 : (int) $row['present_count'],
            'late'    => $row === null ? 0 : (int) $row['late_count'],
            'absent'  => $row === null ? 0 : (int) $row['absent_count'],
            'pending' => $row === null ? 0 : (int) $row['pending_count'],
        ];
    }

    /**
     * Menyusun ekspresi agregasi kartu kehadiran.
     *
     * Nilai status diambil dari enum dan bukan input pengguna, sehingga aman
     * ditempel pada klausa `SELECT` seperti pola Summary Report.
     *
     * @return string daftar ekspresi `SUM(...) AS alias`
     */
    private function attendanceMetrics(): string
    {
        $status = static fn (AttendanceStatus $case): string => "'" . $case->value . "'";

        return 'SUM(CASE WHEN a.status = ' . $status(AttendanceStatus::Present)
            . ' THEN 1 ELSE 0 END) AS present_count, '
            . 'SUM(CASE WHEN a.late_minutes > 0 THEN 1 ELSE 0 END) AS late_count, '
            . 'SUM(CASE WHEN a.status = ' . $status(AttendanceStatus::Absent)
            . ' THEN 1 ELSE 0 END) AS absent_count, '
            . 'SUM(CASE WHEN a.status = ' . $status(AttendanceStatus::Pending)
            . ' THEN 1 ELSE 0 END) AS pending_count';
    }

    /**
     * Menerapkan filter departemen pada query kehadiran.
     *
     * Departemen `0` tetap dipakai sebagai filter sehingga supervisor tanpa
     * departemen tidak pernah menerima seluruh data.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder      query builder
     * @param int|null                                  $departmentId ID departemen, null untuk semua
     */
    private function applyDepartmentFilter(BaseBuilder $builder, ?int $departmentId): void
    {
        if ($departmentId === null) {
            return;
        }

        $builder
            ->join('employees e', 'e.id = a.employee_id')
            ->where('e.department_id', $departmentId);
    }
}
