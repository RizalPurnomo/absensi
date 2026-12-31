<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Domain\Api\ApiPageResult;
use App\Domain\Api\ApiReadEndpoint;
use App\Domain\Api\ApiReadQuery;
use App\Domain\Api\ApiValidationException;
use App\Domain\Attendance\PeriodRange;
use App\Domain\Report\AttendanceDescription;
use App\Repositories\AttendanceReportRepository;
use App\Repositories\EmployeeRepository;
use App\Repositories\RawLogRepository;

/**
 * Menyediakan data baca untuk endpoint API aplikasi kepegawaian.
 *
 * Layer: Service. Validasi parameter didelegasikan ke `ApiReadQuery`, query
 * dibaca dari repository yang sama dengan laporan web, dan setiap baris dipetakan
 * ke kontrak JSON `docs/API.md`. Service ini tidak pernah menulis ke database.
 *
 * Aturan bisnis: docs/API.md bagian 2–3 dan docs/UI_REPORTS.md bagian 7.4.
 */
final class ApiReadService
{
    /**
     * @param EmployeeRepository         $employees        data master pegawai
     * @param AttendanceReportRepository $attendanceReports data kehadiran harian
     * @param RawLogRepository           $rawLogs          data tap mentah
     */
    public function __construct(
        private readonly EmployeeRepository $employees,
        private readonly AttendanceReportRepository $attendanceReports,
        private readonly RawLogRepository $rawLogs,
    ) {
    }

    /**
     * Mengambil satu halaman master pegawai sesuai filter API.
     *
     * @param array<string, mixed> $raw parameter query mentah
     *
     * @return ApiPageResult halaman pegawai dan metadata paginasi
     *
     * @throws ApiValidationException bila parameter tidak sah
     */
    public function employees(array $raw): ApiPageResult
    {
        $query  = ApiReadQuery::fromArray($raw, ApiReadEndpoint::Employees);
        $status = $query->employeeStatus;
        $deptId = $query->departmentId ?? 0;
        $offset = ($query->page - 1) * $query->perPage;

        $total = $this->employees->countAll('', $status, $deptId, $query->employeeIds);
        $rows  = $this->employees->findPage('', $status, $deptId, $query->perPage, $offset, $query->employeeIds);

        return new ApiPageResult(
            array_map(static fn (array $row): array => self::mapEmployee($row), $rows),
            $query->page,
            $query->perPage,
            $total,
        );
    }

    /**
     * Mengambil satu halaman Attendance Report sesuai filter API.
     *
     * Keterangan diturunkan dengan aturan yang sama seperti laporan web agar
     * kedua kanal menghasilkan nilai identik (T-024).
     *
     * @param array<string, mixed> $raw parameter query mentah
     *
     * @return ApiPageResult halaman kehadiran dan metadata paginasi
     *
     * @throws ApiValidationException bila parameter tidak sah
     */
    public function attendanceReport(array $raw): ApiPageResult
    {
        $query  = ApiReadQuery::fromArray($raw, ApiReadEndpoint::AttendanceReport);
        $range  = $this->requireRange($query->range);
        $status = $query->status !== '' ? $query->status : null;
        $offset = ($query->page - 1) * $query->perPage;

        $total = $this->attendanceReports->count(
            $range->start(),
            $range->end(),
            $query->departmentId,
            $query->employeeIds,
            $status,
        );
        $rows = $this->attendanceReports->findPage(
            $range->start(),
            $range->end(),
            $query->departmentId,
            $query->employeeIds,
            $status,
            $query->perPage,
            $offset,
        );

        return new ApiPageResult(
            array_map(static fn (array $row): array => self::mapAttendance($row), $rows),
            $query->page,
            $query->perPage,
            $total,
        );
    }

    /**
     * Mengambil satu halaman log tap mentah sesuai filter API.
     *
     * @param array<string, mixed> $raw parameter query mentah
     *
     * @return ApiPageResult halaman log tap dan metadata paginasi
     *
     * @throws ApiValidationException bila parameter tidak sah
     */
    public function rawData(array $raw): ApiPageResult
    {
        $query  = ApiReadQuery::fromArray($raw, ApiReadEndpoint::RawData);
        $range  = $this->requireRange($query->range);
        $offset = ($query->page - 1) * $query->perPage;

        $total = $this->rawLogs->countForRange($range->start(), $range->end(), null, $query->pins);
        $rows  = $this->rawLogs->findForRange(
            $range->start(),
            $range->end(),
            null,
            $query->pins,
            $query->perPage,
            $offset,
        );

        return new ApiPageResult(
            array_map(static fn (array $row): array => self::mapRawLog($row), $rows),
            $query->page,
            $query->perPage,
            $total,
        );
    }

    /**
     * Memastikan endpoint berbasis periode memperoleh rentang tanggal yang sah.
     *
     * @param PeriodRange|null $range rentang hasil validasi query
     *
     * @return PeriodRange rentang yang dijamin tidak null
     *
     * @throws ApiValidationException bila rentang tidak tersedia
     */
    private function requireRange(?PeriodRange $range): PeriodRange
    {
        if ($range === null) {
            throw new ApiValidationException(['start_date' => 'Wajib diisi dengan format Y-m-d.']);
        }

        return $range;
    }

    /**
     * Memetakan satu baris master pegawai ke kontrak JSON API.
     *
     * @param array<string, mixed> $row baris dari repository
     *
     * @return array<string, mixed> field sesuai docs/API.md §3
     */
    private static function mapEmployee(array $row): array
    {
        return [
            'id'               => (int) $row['id'],
            'employee_no'      => (string) $row['employee_no'],
            'pin'              => (string) $row['pin'],
            'nik'              => self::nullableString($row['nik'] ?? null),
            'name'             => (string) $row['name'],
            'department_id'    => (int) $row['department_id'],
            'department_code'  => self::nullableString($row['department_code'] ?? null),
            'department_name'  => self::nullableString($row['department_name'] ?? null),
            'position'         => self::nullableString($row['position'] ?? null),
            'join_date'        => self::nullableString($row['join_date'] ?? null),
            'resign_date'      => self::nullableString($row['resign_date'] ?? null),
            'status'           => (string) $row['status'],
        ];
    }

    /**
     * Memetakan satu baris kehadiran ke kontrak JSON API.
     *
     * @param array<string, mixed> $row baris dari repository
     *
     * @return array<string, mixed> field sesuai docs/API.md §3.1
     */
    private static function mapAttendance(array $row): array
    {
        return [
            'employee_id'         => (int) $row['employee_id'],
            'employee_no'         => (string) $row['employee_no'],
            'name'                => (string) $row['employee_name'],
            'department_code'     => self::nullableString($row['department_code'] ?? null),
            'work_date'           => (string) $row['work_date'],
            'shift_code'          => self::nullableString($row['shift_code'] ?? null),
            'shift_start'         => self::nullableString($row['shift_start'] ?? null),
            'shift_end'           => self::nullableString($row['shift_end'] ?? null),
            'first_in'            => self::nullableString($row['first_in'] ?? null),
            'last_out'            => self::nullableString($row['last_out'] ?? null),
            'punch_count'         => (int) $row['punch_count'],
            'status'              => (string) $row['status'],
            'description'         => AttendanceDescription::derive(
                (string) $row['status'],
                (int) $row['late_minutes'],
                (int) $row['early_leave_minutes'],
                self::nullableString($row['exception_name'] ?? null),
                self::nullableString($row['holiday_name'] ?? null),
            ),
            'exception_type_code' => self::nullableString($row['exception_type_code'] ?? null),
            'late_minutes'        => (int) $row['late_minutes'],
            'early_leave_minutes' => (int) $row['early_leave_minutes'],
            'work_minutes'        => (int) $row['work_minutes'],
            'overtime_minutes'    => (int) $row['overtime_minutes'],
            'is_manual_override'  => (int) ($row['is_manual_override'] ?? 0),
            'is_locked'           => (int) ($row['is_locked'] ?? 0),
        ];
    }

    /**
     * Memetakan satu baris tap mentah ke kontrak JSON API.
     *
     * Nama mengikuti urutan pegawai master, lalu nama tarikan mesin; bila keduanya
     * tidak ada, `name` bernilai null agar klien dapat membedakan tap belum terdaftar.
     *
     * @param array<string, mixed> $row baris dari repository
     *
     * @return array<string, mixed> field sesuai docs/API.md §3.2
     */
    private static function mapRawLog(array $row): array
    {
        $employeeName = self::nullableString($row['employee_name'] ?? null);
        $deviceName   = self::nullableString($row['device_user_name'] ?? null);

        return [
            'id'                  => (int) $row['id'],
            'pin'                 => (string) $row['pin'],
            'employee_id'         => isset($row['employee_id']) ? (int) $row['employee_id'] : null,
            'employee_no'         => self::nullableString($row['employee_no'] ?? null),
            'name'                => $employeeName ?? $deviceName,
            'punch_time'          => (string) $row['punch_time'],
            'status_code'         => isset($row['status_code']) ? (int) $row['status_code'] : null,
            'verify_type'         => isset($row['verify_type']) ? (int) $row['verify_type'] : null,
            'work_code'           => self::nullableString($row['work_code'] ?? null),
            'device_serial_number' => (string) $row['serial_number'],
        ];
    }

    /**
     * Mengubah nilai kolom nullable menjadi string atau null.
     *
     * @param mixed $value nilai mentah dari database
     *
     * @return string|null representasi string, atau null
     */
    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
