<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Api\ApiReadEndpoint;
use App\Domain\Api\ApiReadQuery;
use App\Domain\Api\ApiValidationException;
use App\Domain\Attendance\PeriodRange;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Menguji validasi dan normalisasi parameter query endpoint baca API (T-044).
 *
 * Aturan bisnis: docs/API.md bagian 2–3 dan docs/UI_REPORTS.md bagian 7.4.
 *
 * @internal
 */
final class ApiReadQueryTest extends CIUnitTestCase
{
    /**
     * Nilai bawaan pagination dan filter kosong harus konsisten untuk semua endpoint.
     */
    public function testDefaultsAreApplied(): void
    {
        $query = ApiReadQuery::fromArray([], ApiReadEndpoint::Employees);

        self::assertSame(1, $query->page);
        self::assertSame(ApiReadQuery::DEFAULT_PER_PAGE, $query->perPage);
        self::assertSame([], $query->employeeIds);
        self::assertSame([], $query->pins);
        self::assertNull($query->departmentId);
        self::assertSame('', $query->status);
        self::assertSame('', $query->employeeStatus);
        self::assertNull($query->range);
    }

    /**
     * Rentang 31 hari diterima, sedangkan rentang 32 hari ditolak.
     */
    public function testValidatesMaximum31DayRange(): void
    {
        $query = ApiReadQuery::fromArray(
            ['start_date' => '2026-12-01', 'end_date' => '2026-12-31'],
            ApiReadEndpoint::AttendanceReport,
        );

        self::assertInstanceOf(PeriodRange::class, $query->range);
        self::assertSame('2026-12-01', $query->range->start());
        self::assertSame('2026-12-31', $query->range->end());

        $this->assertValidationFails(
            ['start_date' => '2026-12-01', 'end_date' => '2027-01-01'],
            ApiReadEndpoint::AttendanceReport,
            'end_date',
        );
    }

    /**
     * Tanggal wajib untuk endpoint berbasis periode dan format serta urutan harus sah.
     */
    public function testRequiresValidDateRangeForPeriodEndpoints(): void
    {
        $this->assertValidationFails([], ApiReadEndpoint::AttendanceReport, 'start_date');
        $this->assertValidationFails(
            ['start_date' => '2026-12-01'],
            ApiReadEndpoint::RawData,
            'end_date',
        );
        $this->assertValidationFails(
            ['start_date' => '2026-02-31', 'end_date' => '2026-03-01'],
            ApiReadEndpoint::AttendanceReport,
            'start_date',
        );
        $this->assertValidationFails(
            ['start_date' => '2026-12-05', 'end_date' => '2026-12-01'],
            ApiReadEndpoint::RawData,
            'end_date',
        );
    }

    /**
     * Paginasi dibatasi 1–500 dan nilai bukan bilangan bulat ditolak.
     */
    public function testValidatesPaginationBounds(): void
    {
        $query = ApiReadQuery::fromArray(['page' => '3', 'per_page' => '500'], ApiReadEndpoint::Employees);

        self::assertSame(3, $query->page);
        self::assertSame(500, $query->perPage);

        $this->assertValidationFails(['page' => '0'], ApiReadEndpoint::Employees, 'page');
        $this->assertValidationFails(['per_page' => '501'], ApiReadEndpoint::Employees, 'per_page');
        $this->assertValidationFails(['per_page' => 'abc'], ApiReadEndpoint::Employees, 'per_page');
    }

    /**
     * Daftar ID pegawai, PIN, departemen, dan status dinormalkan atau ditolak.
     */
    public function testValidatesEmployeeDepartmentAndStatusFilters(): void
    {
        $query = ApiReadQuery::fromArray([
            'status'        => 'inactive',
            'department_id' => '2',
            'employee_ids'  => ['12', 34, '12'],
            'pins'          => ['1001', ' 1002 '],
        ], ApiReadEndpoint::Employees);

        self::assertSame('inactive', $query->employeeStatus);
        self::assertSame(2, $query->departmentId);
        self::assertSame([12, 34], $query->employeeIds);
        self::assertSame(['1001', '1002'], $query->pins);

        $report = ApiReadQuery::fromArray([
            'start_date' => '2026-12-01',
            'end_date'   => '2026-12-01',
            'status'     => 'HADIR',
        ], ApiReadEndpoint::AttendanceReport);
        self::assertSame('HADIR', $report->status);

        $this->assertValidationFails(['status' => 'UNKNOWN'], ApiReadEndpoint::Employees, 'status');
        $this->assertValidationFails(['status' => 'UNKNOWN'], ApiReadEndpoint::AttendanceReport, 'status');
        $this->assertValidationFails(['department_id' => '0'], ApiReadEndpoint::Employees, 'department_id');
        $this->assertValidationFails(['employee_ids' => ['abc']], ApiReadEndpoint::Employees, 'employee_ids');
        $this->assertValidationFails(['pins' => [str_repeat('1', 21)]], ApiReadEndpoint::RawData, 'pins');
    }

    /**
     * Memastikan field yang dilanggar muncul pada detail error validasi.
     *
     * @param array<string, mixed> $raw    parameter query uji
     * @param ApiReadEndpoint      $endpoint endpoint yang divalidasi
     * @param string               $field   kunci field yang diharapkan gagal
     */
    private function assertValidationFails(array $raw, ApiReadEndpoint $endpoint, string $field): void
    {
        try {
            ApiReadQuery::fromArray($raw, $endpoint);
            self::fail('Ekspektasi ApiValidationException untuk field ' . $field . ' tidak terpenuhi.');
        } catch (ApiValidationException $exception) {
            self::assertArrayHasKey($field, $exception->details);
        }
    }
}
