<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use App\Services\SummaryReportService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use DateTimeImmutable;

/**
 * Menguji export CSV ketiga laporan: hak akses, isi berkas, UTF-8 BOM,
 * pembatasan supervisor, subtotal Summary Report, dan streaming 10.000 baris.
 *
 * Fixture sengaja memuat dua departemen, dua mesin, log mentah terpetakan dan
 * belum terpetakan, serta baris kehadiran beberapa status.
 *
 * @internal
 */
final class ReportExportTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Waktu acuan data uji. */
    private const NOW = '2026-12-15 12:00:00';

    /** BOM UTF-8 yang harus menjadi awal setiap berkas. */
    private const BOM = "\xEF\xBB\xBF";

    /**
     * Menyiapkan data master, log mentah, dan kehadiran untuk seluruh skenario.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->table('departments')->insertBatch([
            $this->departmentRow(1, 'OPS', 'Operasional'),
            $this->departmentRow(2, 'GDG', 'Gudang'),
        ]);

        $this->db->table('employees')->insertBatch([
            $this->employeeRow(1, 'E001', '1001', 'Andi Pratama', 1),
            $this->employeeRow(2, 'E002', '1002', 'Budi Santoso', 2),
            $this->employeeRow(3, 'E003', '1003', 'Cici Lestari', 1),
        ]);

        $this->db->table('devices')->insert([
            'id'                 => 1,
            'serial_number'      => 'SN001',
            'name'               => 'Mesin Depan',
            'location'           => null,
            'ip_address'         => null,
            'timezone'           => 'Asia/Jakarta',
            'firmware'           => null,
            'push_version'       => null,
            'last_seen_at'       => null,
            'last_attlog_stamp'  => null,
            'last_operlog_stamp' => null,
            'status'             => 'active',
            'created_at'         => self::NOW,
            'updated_at'         => null,
        ]);

        $this->db->table('shifts')->insert([
            'id'         => 1,
            'code'       => 'PAGI',
            'name'       => 'Shift Pagi',
            'start_time' => '08:00:00',
            'end_time'   => '16:00:00',
            'created_at' => self::NOW,
        ]);

        $this->db->table('exception_types')->insertBatch([
            $this->exceptionRow(1, 'SAKIT', 'Sakit'),
            $this->exceptionRow(2, 'IZIN', 'Izin'),
            $this->exceptionRow(3, 'CUTI', 'Cuti'),
            $this->exceptionRow(4, 'DINAS', 'Dinas Luar'),
        ]);

        $this->db->table('raw_logs')->insertBatch([
            $this->rawLogRow(1, '1001', '2026-12-11 08:01:00', 1),
            $this->rawLogRow(2, '9999', '2026-12-11 08:05:00', null),
        ]);

        $this->db->table('attendance_daily')->insertBatch([
            $this->attendanceRow(1, 1, '2026-12-01', 'HADIR', 25, 10, 395, 60),
            $this->attendanceRow(2, 3, '2026-12-01', 'HADIR', 15, 0, 405, 30),
            $this->attendanceRow(3, 2, '2026-12-02', 'EXCEPTION', 0, 0, 0, 0, 1),
            $this->attendanceRow(4, 1, '2026-12-03', 'ALPHA', 0, 0, 0, 0),
            $this->attendanceRow(5, 2, '2026-12-03', 'PENDING', 0, 0, 0, 0),
        ]);
    }

    /**
     * Membersihkan sesi setelah setiap pengujian.
     */
    protected function tearDown(): void
    {
        $_SESSION = [];

        parent::tearDown();
    }

    /**
     * Setiap endpoint export hanya dapat diakses role yang sama dengan halamannya.
     */
    public function testExportRequiresAllowedRoles(): void
    {
        $this->get('reports/raw/export?date=2026-12-11')->assertRedirectTo('/login');
        $this->getWithSession('reports/raw/export?date=2026-12-11', 'staff')->assertStatus(403);

        $this->getWithSession('reports/raw/export?date=2026-12-11', 'supervisor', 1)->assertStatus(403);
        $this->getWithSession('reports/raw/export?date=2026-12-11', 'hr')->assertStatus(200);
        $this->getWithSession('reports/raw/export?date=2026-12-11', 'admin')->assertStatus(200);

        $this->getWithSession('reports/attendance/export', 'staff')->assertStatus(403);
        $this->getWithSession('reports/attendance/export', 'supervisor', 1)->assertStatus(200);
        $this->getWithSession('reports/attendance/export', 'hr')->assertStatus(200);

        $this->getWithSession('reports/summary/export', 'staff')->assertStatus(403);
        $this->getWithSession('reports/summary/export', 'supervisor', 1)->assertStatus(200);
        $this->getWithSession('reports/summary/export', 'hr')->assertStatus(200);
    }

    /**
     * Berkas Raw Data diawali BOM, memakai header yang benar, dan terformat.
     */
    public function testRawExportHasBomAndFormattedRows(): void
    {
        $response = $this->getWithSession('reports/raw/export?date=2026-12-11', 'hr');

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $response->assertHeader('Content-Disposition', 'attachment; filename="raw-data-2026-12-11.csv"');

        $body = $this->body($response);

        self::assertStringStartsWith(self::BOM, $body);

        $rows = $this->csvRows($body);

        self::assertSame(
            ['Waktu Tap', 'Mesin', 'PIN', 'Nama Pegawai', 'Status Mesin', 'Verify', 'Diterima Pada'],
            $rows[0],
        );
        self::assertContains(
            ['11-12-2026 08:01', 'Mesin Depan', '1001', 'Andi Pratama', 'Aktif', '1', '11-12-2026 08:01'],
            $rows,
        );
        self::assertContains(
            ['11-12-2026 08:05', 'Mesin Depan', '9999', 'Belum terdaftar', 'Aktif', '1', '11-12-2026 08:05'],
            $rows,
        );
        self::assertStringContainsString("\r\n", $body);
    }

    /**
     * Export Attendance memaksa departemen supervisor dan memformat kolom.
     */
    public function testAttendanceExportAppliesSupervisorScopeAndFormatting(): void
    {
        $response = $this->getWithSession(
            'reports/attendance/export?period_start=2026-12-01&period_end=2026-12-03&department=2',
            'supervisor',
            1,
        );

        $response->assertStatus(200);

        $body = $this->body($response);

        self::assertStringStartsWith(self::BOM, $body);

        $rows = $this->csvRows($body);

        self::assertContains(
            [
                '01-12-2026',
                'E001',
                'Andi Pratama',
                'Operasional',
                'PAGI',
                '08:00',
                '16:00',
                'Hadir',
                'Terlambat 25 mnt; Pulang cepat 10 mnt',
                '25',
                '10',
                '6:35',
                '1:00',
            ],
            $rows,
        );
        self::assertContains(
            [
                '01-12-2026',
                'E003',
                'Cici Lestari',
                'Operasional',
                'PAGI',
                '08:00',
                '16:00',
                'Hadir',
                'Terlambat 15 mnt',
                '15',
                '0',
                '6:45',
                '0:30',
            ],
            $rows,
        );
        self::assertStringNotContainsString('Budi Santoso', $body);
    }

    /**
     * Export Summary memuat baris subtotal tiap departemen dan metrik payroll.
     */
    public function testSummaryExportIncludesDepartmentSubtotals(): void
    {
        $response = $this->getWithSession(
            'reports/summary/export?mode=month&month=2026-12',
            'hr',
        );

        $response->assertStatus(200);
        $response->assertHeader('Content-Disposition', 'attachment; filename="summary-2026-12.csv"');

        $body = $this->body($response);

        self::assertStringStartsWith(self::BOM, $body);

        $rows = $this->csvRows($body);

        self::assertSame(
            [
                'No. Pegawai',
                'Nama',
                'Departemen',
                'Hari Kerja Terjadwal',
                'Hadir',
                'Terlambat (hari)',
                'Total Menit Terlambat',
                'Sakit',
                'Izin',
                'Cuti',
                'Dinas Luar',
                'Alpha',
                'Perlu Koreksi',
                'Total Jam Kerja',
                'Total Lembur (jam)',
            ],
            $rows[0],
        );
        self::assertContains(
            ['', 'Subtotal', 'Operasional', '3', '2', '2', '40', '0', '0', '0', '0', '1', '0', '13:20', '1:30'],
            $rows,
        );
        self::assertContains(
            ['', 'Subtotal', 'Gudang', '2', '0', '0', '0', '1', '0', '0', '0', '0', '1', '0:00', '0:00'],
            $rows,
        );
    }

    /**
     * Tombol export tampil pada ketiga halaman laporan.
     */
    public function testReportPagesShowExportButton(): void
    {
        $this->getWithSession('reports/raw?date=2026-12-11', 'hr')->assertSee('Export CSV');
        $this->getWithSession(
            'reports/attendance?period_start=2026-12-01&period_end=2026-12-03',
            'hr',
        )->assertSee('Export CSV');
        $this->getWithSession(
            'reports/summary?mode=month&month=2026-12',
            'hr',
        )->assertSee('Export CSV');
    }

    /**
     * Memastikan 10.000 baris di-stream per potongan tanpa menumpuk di memori.
     */
    public function testTenThousandRowsAreStreamedWithinMemoryLimit(): void
    {
        $rows = [];

        for ($index = 1; $index <= 10000; $index++) {
            $rows[] = [
                'device_id'    => 1,
                'pin'          => sprintf('9%04d', $index),
                'punch_time'   => '2026-10-10 08:00:00',
                'status_code'  => null,
                'verify_type'  => 1,
                'work_code'    => null,
                'raw_line'     => 'log-' . $index,
                'employee_id'  => null,
                'received_at'  => '2026-10-10 08:00:01',
                'processed_at' => null,
            ];

            if (count($rows) === 1000) {
                $this->db->table('raw_logs')->insertBatch($rows);
                $rows = [];
            }
        }

        $export = Services::rawReportService(false)->export(
            '2026-10-10',
            '2026-10-10',
            null,
            [],
            $this->now(),
        );

        memory_reset_peak_usage();
        $baseline = memory_get_usage(true);
        $count    = 0;

        foreach ($export->rows as $row) {
            self::assertCount(7, $row);
            $count++;
        }

        $peak = memory_get_peak_usage(true);

        self::assertSame(10000, $count);
        self::assertLessThan(
            $baseline + 8 * 1024 * 1024,
            $peak,
            'Export CSV menahan terlalu banyak baris di memori.',
        );
    }

    /**
     * Mengurai isi CSV menjadi daftar baris sel, tanpa BOM.
     *
     * @param string $body isi berkas CSV
     *
     * @return list<list<string>> baris CSV hasil parsing
     */
    private function csvRows(string $body): array
    {
        if (str_starts_with($body, self::BOM)) {
            $body = substr($body, strlen(self::BOM));
        }

        $lines = preg_split('/\r\n/', $body);

        if ($lines === false) {
            return [];
        }

        $rows = [];

        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }

            $row = str_getcsv($line, ',', '"', '');

            $rows[] = array_map(static fn (mixed $value): string => (string) $value, $row);
        }

        return $rows;
    }

    /**
     * Mengambil isi respons sebagai string.
     *
     * @param TestResponse $response respons hasil request
     *
     * @return string isi berkas CSV
     */
    private function body(TestResponse $response): string
    {
        $body = $response->response()->getBody();

        return is_string($body) ? $body : '';
    }

    /**
     * Mengirim GET dengan sesi pengguna tertentu.
     *
     * @param string   $path         path tujuan
     * @param string   $role         role pengguna uji
     * @param int|null $departmentId ID departemen pengguna, atau null
     *
     * @return TestResponse respons hasil request
     */
    private function getWithSession(string $path, string $role, ?int $departmentId = null): TestResponse
    {
        return $this->withSession($this->authSession($role, $departmentId))->get($path);
    }

    /**
     * Membuat isi sesi pengguna yang sudah login.
     *
     * @param string   $role         role pengguna uji
     * @param int|null $departmentId ID departemen pengguna, atau null
     *
     * @return array<string, mixed> data sesi pengguna
     */
    private function authSession(string $role, ?int $departmentId = null): array
    {
        return [
            AuthService::SESSION_KEY => [
                'id'                   => 1,
                'username'             => $role,
                'name'                 => ucfirst($role) . ' Uji',
                'role'                 => $role,
                'department_id'        => $departmentId,
                'must_change_password' => false,
            ],
        ];
    }

    /**
     * Membuat waktu acuan data uji.
     *
     * @return DateTimeImmutable waktu `2026-12-15 12:00:00`
     */
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }

    /**
     * Membuat baris departemen uji.
     *
     * @param int    $id   ID departemen
     * @param string $code kode departemen
     * @param string $name nama departemen
     *
     * @return array<string, mixed> baris siap insert
     */
    private function departmentRow(int $id, string $code, string $name): array
    {
        return [
            'id'         => $id,
            'parent_id'  => null,
            'code'       => $code,
            'name'       => $name,
            'created_at' => self::NOW,
        ];
    }

    /**
     * Membuat baris pegawai uji.
     *
     * @param int    $id           ID pegawai
     * @param string $employeeNo   nomor pegawai
     * @param string $pin          PIN mesin
     * @param string $name         nama pegawai
     * @param int    $departmentId ID departemen
     *
     * @return array<string, mixed> baris siap insert
     */
    private function employeeRow(
        int $id,
        string $employeeNo,
        string $pin,
        string $name,
        int $departmentId,
    ): array {
        return [
            'id'            => $id,
            'employee_no'   => $employeeNo,
            'pin'           => $pin,
            'name'          => $name,
            'department_id' => $departmentId,
            'join_date'     => '2025-01-01',
            'resign_date'   => null,
            'status'        => 'active',
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Membuat baris jenis exception uji.
     *
     * @param int    $id   ID jenis exception
     * @param string $code kode jenis exception
     * @param string $name nama jenis exception
     *
     * @return array<string, mixed> baris siap insert
     */
    private function exceptionRow(int $id, string $code, string $name): array
    {
        return [
            'id'         => $id,
            'code'       => $code,
            'name'       => $name,
            'created_at' => self::NOW,
        ];
    }

    /**
     * Membuat satu baris log mentah uji.
     *
     * @param int      $id         ID log
     * @param string   $pin        PIN mesin
     * @param string   $punchTime  waktu tap `Y-m-d H:i:s`
     * @param int|null $employeeId ID pegawai terpetakan, atau null
     *
     * @return array<string, mixed> baris siap insert
     */
    private function rawLogRow(int $id, string $pin, string $punchTime, ?int $employeeId): array
    {
        return [
            'id'           => $id,
            'device_id'    => 1,
            'pin'          => $pin,
            'punch_time'   => $punchTime,
            'status_code'  => 0,
            'verify_type'  => 1,
            'work_code'    => null,
            'raw_line'     => 'log-' . $id,
            'employee_id'  => $employeeId,
            'received_at'  => $punchTime,
            'processed_at' => null,
        ];
    }

    /**
     * Membuat satu baris kehadiran uji.
     *
     * @param int      $id            ID baris
     * @param int      $employeeId    ID pegawai
     * @param string   $workDate      tanggal kerja `Y-m-d`
     * @param string   $status        status kehadiran
     * @param int      $lateMinutes   menit terlambat
     * @param int      $earlyMinutes  menit pulang cepat
     * @param int      $workMinutes   menit kerja
     * @param int      $overtime      menit lembur
     * @param int|null $exceptionType ID jenis exception, atau null
     *
     * @return array<string, mixed> baris siap insert
     */
    private function attendanceRow(
        int $id,
        int $employeeId,
        string $workDate,
        string $status,
        int $lateMinutes,
        int $earlyMinutes,
        int $workMinutes,
        int $overtime,
        ?int $exceptionType = null,
    ): array {
        return [
            'id'                  => $id,
            'employee_id'         => $employeeId,
            'work_date'           => $workDate,
            'shift_id'            => 1,
            'shift_start'         => $workDate . ' 08:00:00',
            'shift_end'           => $workDate . ' 16:00:00',
            'first_in'            => $status === 'HADIR' ? $workDate . ' 08:00:00' : null,
            'last_out'            => $status === 'HADIR' ? $workDate . ' 16:00:00' : null,
            'punch_count'         => $status === 'HADIR' ? 2 : 0,
            'status'              => $status,
            'exception_type_id'   => $exceptionType,
            'late_minutes'        => $lateMinutes,
            'early_leave_minutes' => $earlyMinutes,
            'work_minutes'        => $workMinutes,
            'overtime_minutes'    => $overtime,
            'calculated_at'       => self::NOW,
            'created_at'          => self::NOW,
        ];
    }
}
