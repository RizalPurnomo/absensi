<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * Menguji halaman Attendance Report lewat pipeline HTTP (T-024).
 *
 * Fixture memuat dua departemen agar pembatasan supervisor dapat dibuktikan,
 * serta status HADIR, EXCEPTION, dan LIBUR untuk menguji kolom Keterangan.
 *
 * @internal
 */
final class AttendanceReportControllerTest extends CIUnitTestCase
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

    /**
     * Menyiapkan departemen, pegawai, shift, exception, libur, dan kehadiran.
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
        ]);

        $this->db->table('shifts')->insert([
            'id'         => 1,
            'code'       => 'PAGI',
            'name'       => 'Shift Pagi',
            'start_time' => '08:00:00',
            'end_time'   => '16:00:00',
            'created_at' => self::NOW,
        ]);

        $this->db->table('exception_types')->insert([
            'id'         => 1,
            'code'       => 'SAKIT',
            'name'       => 'Sakit',
            'created_at' => self::NOW,
        ]);

        $this->db->table('holidays')->insert([
            'id'           => 1,
            'holiday_date' => '2026-12-25',
            'name'         => 'Natal',
            'type'         => 'national',
            'created_at'   => self::NOW,
        ]);

        $this->db->table('attendance_daily')->insertBatch([
            $this->attendanceRow(1, 1, '2026-12-01', 'HADIR', 25, 10, 395, 60),
            $this->attendanceRow(2, 2, '2026-12-01', 'EXCEPTION', 0, 0, 0, 0, 1),
            $this->attendanceRow(3, 1, '2026-12-25', 'LIBUR', 0, 0, 0, 0, null, null),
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
     * Laporan dapat diakses admin, HR, dan supervisor, tetapi bukan role asing.
     */
    public function testAccessIsRestrictedToAllowedRoles(): void
    {
        $this->get('reports/attendance')->assertRedirectTo('/login');
        $this->getWithSession('reports/attendance', 'staff')->assertStatus(403);
        $this->getWithSession('reports/attendance', 'supervisor', 1)->assertStatus(200);
        $this->getWithSession('reports/attendance', 'hr')->assertStatus(200);
        $this->getWithSession('reports/attendance', 'admin')->assertStatus(200);
    }

    /**
     * Supervisor melihat departemennya sendiri walau query meminta departemen lain.
     */
    public function testSupervisorIsForcedToOwnDepartment(): void
    {
        $result = $this->getWithSession(
            'reports/attendance?period_start=2026-12-01&period_end=2026-12-05&department=2',
            'supervisor',
            1,
        );

        $result->assertStatus(200);
        $result->assertSee('Andi Pratama');
        $result->assertDontSee('Budi Santoso');
        $result->assertSee('Operasional');
        $result->assertDontSee('Semua departemen');
    }

    /**
     * Halaman menampilkan seluruh kolom, status, dan keterangan turunan.
     */
    public function testIndexRendersColumnsAndDerivedDescriptions(): void
    {
        $result = $this->getWithSession(
            'reports/attendance?period_start=2026-12-01&period_end=2026-12-25',
            'hr',
        );

        $result->assertStatus(200);
        $result->assertSee('3 baris ditemukan');
        $result->assertSee('Andi Pratama');
        $result->assertSee('Budi Santoso');
        $result->assertSee('PAGI');
        $result->assertSee('Terlambat 25 mnt; Pulang cepat 10 mnt');
        $result->assertSee('Sakit');
        $result->assertSee('Natal');
        $result->assertSee('6:35');
        $result->assertSee('1:00');
    }

    /**
     * Filter status mempersempit hasil dan status tidak dikenal diabaikan.
     */
    public function testIndexAppliesStatusFilterAndIgnoresUnknownStatus(): void
    {
        $hadir = $this->getWithSession(
            'reports/attendance?period_start=2026-12-01&period_end=2026-12-31&status=HADIR',
            'hr',
        );

        $hadir->assertSee('1 baris ditemukan');
        $hadir->assertSee('Andi Pratama');
        $hadir->assertSee('Terlambat 25 mnt; Pulang cepat 10 mnt');
        $hadir->assertDontSee('Sakit');
        $hadir->assertDontSee('Natal');

        $unknown = $this->getWithSession(
            'reports/attendance?period_start=2026-12-01&period_end=2026-12-31&status=TIDAK_ADA',
            'hr',
        );

        $unknown->assertSee('3 baris ditemukan');
    }

    /**
     * Filter multi-pegawai menyaring baris untuk beberapa pegawai terpilih sekaligus.
     */
    public function testIndexAppliesMultipleEmployeesFilter(): void
    {
        $result = $this->getWithSession(
            'reports/attendance?period_start=2026-12-01&period_end=2026-12-31&employees[]=1&employees[]=2',
            'hr',
        );

        $result->assertStatus(200);
        $result->assertSee('3 baris ditemukan');

        $onlySecond = $this->getWithSession(
            'reports/attendance?period_start=2026-12-01&period_end=2026-12-31&employees[]=2',
            'hr',
        );

        $onlySecond->assertStatus(200);
        $onlySecond->assertSee('1 baris ditemukan');
        $onlySecond->assertSee('Budi Santoso');

        // Nama tidak boleh muncul sebagai baris tabel; dropdown filter memang memuat opsi pegawai.
        $body = (string) $onlySecond->response()->getBody();
        self::assertStringNotContainsString('<td>Andi Pratama</td>', $body);
    }

    /**
     * Periode tidak valid atau lebih dari 31 hari diberi peringatan.
     */
    public function testInvalidOrTooLongPeriodFallsBackToCurrentMonthWithWarning(): void
    {
        $result = $this->getWithSession(
            'reports/attendance?period_start=2026-12-01&period_end=2027-01-15',
            'hr',
        );

        $result->assertStatus(200);
        $result->assertSee('Periode tidak valid atau melebihi 31 hari');
    }

    /**
     * Paginasi membagi 26 baris menjadi dua halaman di sisi server.
     */
    public function testIndexPaginatesRowsOnTheServer(): void
    {
        $rows = [];

        for ($day = 1; $day <= 26; $day++) {
            $rows[] = $this->attendanceRow(
                100 + $day,
                1,
                sprintf('2026-11-%02d', $day),
                'HADIR',
                0,
                0,
                420,
                0,
            );
        }

        $this->db->table('attendance_daily')->insertBatch($rows);

        $first = $this->getWithSession(
            'reports/attendance?period_start=2026-11-01&period_end=2026-11-26',
            'hr',
        );

        $first->assertSee('26 baris ditemukan');
        $first->assertSee('25-11-2026');
        $first->assertSee('Halaman');

        $second = $this->getWithSession(
            'reports/attendance?period_start=2026-11-01&period_end=2026-11-26&page=2',
            'hr',
        );

        $second->assertSee('26-11-2026');
        $second->assertDontSee('25-11-2026');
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
     * @param int|null $shiftId       ID shift, atau null untuk OFF/LIBUR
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
        ?int $shiftId = 1,
    ): array {
        return [
            'id'                  => $id,
            'employee_id'         => $employeeId,
            'work_date'           => $workDate,
            'shift_id'            => $shiftId,
            'shift_start'         => $shiftId === null ? null : $workDate . ' 08:00:00',
            'shift_end'           => $shiftId === null ? null : $workDate . ' 16:00:00',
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
