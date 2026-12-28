<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * Menguji halaman Calculate lewat pipeline HTTP: akses role, hitung ulang,
 * override manual, dan kunci/buka kunci periode (T-022).
 *
 * @internal
 */
final class CalculateControllerTest extends CIUnitTestCase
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
    private const NOW = '2026-12-01 00:00:00';

    /** ID pengguna admin pada fixture. */
    private const ADMIN_ID = 1;

    /** ID pengguna HR pada fixture. */
    private const HR_ID = 2;

    /**
     * Menyiapkan departemen, pegawai, dan pengguna uji.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->table('departments')->insertBatch([
            ['id' => 1, 'parent_id' => null, 'code' => 'OPS', 'name' => 'Operasional', 'created_at' => self::NOW],
            ['id' => 2, 'parent_id' => null, 'code' => 'FIN', 'name' => 'Keuangan', 'created_at' => self::NOW],
        ]);

        $this->db->table('employees')->insertBatch([
            $this->employeeRow(1, 'E001', '1001', 'active', 1),
            $this->employeeRow(2, 'E002', '1002', 'active', 2),
            $this->employeeRow(3, 'E003', '1003', 'inactive', 1),
        ]);

        $this->db->table('users')->insertBatch([
            $this->userRow(self::ADMIN_ID, 'admin', 'admin'),
            $this->userRow(self::HR_ID, 'hr', 'hr'),
            $this->userRow(3, 'spv', 'supervisor'),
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
     * Halaman Calculate hanya untuk admin dan HR.
     */
    public function testAccessIsRestrictedToAdminAndHr(): void
    {
        $this->get('calculate')->assertRedirectTo('/login');
        $this->getWithSession('calculate', 'supervisor')->assertStatus(403);
        $this->getWithSession('calculate', 'hr')->assertStatus(200);
        $this->getWithSession('calculate', 'admin')->assertStatus(200);
    }

    /**
     * Halaman menampilkan daftar koreksi dan peringatan pegawai tanpa jadwal.
     */
    public function testIndexRendersCorrectionsAndScheduleWarning(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING');

        $result = $this->getWithSession(
            'calculate?period_start=2026-12-01&period_end=2026-12-03',
            'hr',
        );

        $result->assertStatus(200);
        $result->assertSee('Baris yang perlu koreksi');
        $result->assertSee('Perlu Koreksi');
        $result->assertSee('Pegawai E001');
        $result->assertSee('Peringatan: pegawai aktif tanpa jadwal');
        $result->assertSee('Pegawai E002');
    }

    /**
     * Hitung ulang manual mengantrikan pegawai aktif pada departemen terpilih.
     */
    public function testEnqueueQueuesActiveEmployeesOfSelectedDepartment(): void
    {
        $result = $this->postWithCsrf(
            'calculate/enqueue',
            [
                'period_start'  => '2026-12-01',
                'period_end'    => '2026-12-03',
                'department_id' => '1',
            ],
            $this->authSession('hr'),
        );

        $result->assertRedirectTo('calculate?period_start=2026-12-01&period_end=2026-12-03&autoprocess=1&department=1');
        $result->assertSessionHas('success');

        self::assertSame(3, $this->db->table('calculation_queue')->countAllResults());
        self::assertSame(3, $this->db->table('calculation_queue')->where('employee_id', 1)->countAllResults());
        self::assertSame(0, $this->db->table('calculation_queue')->where('employee_id', 2)->countAllResults());
        self::assertSame(0, $this->db->table('calculation_queue')->where('employee_id', 3)->countAllResults());
    }

    /**
     * Override manual dari form menyimpan koreksi dan mencatat audit.
     */
    public function testOverrideSavesRowAndAudit(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING');

        $result = $this->postWithCsrf(
            'calculate/override',
            [
                'period_start'        => '2026-12-01',
                'period_end'          => '2026-12-03',
                'department_id'       => '',
                'employee_id'         => '1',
                'work_date'           => '2026-12-01',
                'status'              => 'HADIR',
                'late_minutes'        => '15',
                'early_leave_minutes' => '',
                'work_minutes'        => '420',
                'overtime_minutes'    => '',
                'manual_note'         => 'Koreksi HR',
            ],
            $this->authSession('hr'),
        );

        $result->assertRedirectTo('calculate?period_start=2026-12-01&period_end=2026-12-03');
        $result->assertSessionHas('success');

        $row = $this->attendanceRow(1, '2026-12-01');
        self::assertNotNull($row);
        self::assertSame('HADIR', (string) $row['status']);
        self::assertSame(15, (int) $row['late_minutes']);
        self::assertSame(420, (int) $row['work_minutes']);
        self::assertSame('Koreksi HR', (string) $row['manual_note']);
        self::assertSame(1, (int) $row['is_manual_override']);

        $audit = $this->db->table('audit_logs')->where('action', 'attendance_override')->get(1)->getRowArray();
        self::assertNotNull($audit);
        self::assertSame(self::HR_ID, (int) $audit['user_id']);
    }

    /**
     * Override pada baris terkunci ditolak dengan flash error.
     */
    public function testOverrideRejectsLockedRow(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING', 1);

        $result = $this->postWithCsrf(
            'calculate/override',
            [
                'period_start' => '2026-12-01',
                'period_end'   => '2026-12-03',
                'employee_id'  => '1',
                'work_date'    => '2026-12-01',
                'status'       => 'HADIR',
                'manual_note'  => 'Koreksi HR',
            ],
            $this->authSession('hr'),
        );

        $result->assertRedirectTo('calculate?period_start=2026-12-01&period_end=2026-12-03');
        $result->assertSessionHas('error');

        self::assertSame('PENDING', (string) ($this->attendanceRow(1, '2026-12-01')['status'] ?? ''));
        self::assertSame(0, $this->db->table('audit_logs')->countAllResults());
    }

    /**
     * Periode dengan baris PENDING tidak dapat dikunci tanpa paksa.
     */
    public function testLockIsBlockedByPendingRows(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING');

        $result = $this->postWithCsrf(
            'calculate/lock',
            [
                'period_start' => '2026-12-01',
                'period_end'   => '2026-12-03',
                'lock_note'    => '',
            ],
            $this->authSession('admin'),
        );

        $result->assertRedirectTo('calculate?period_start=2026-12-01&period_end=2026-12-03');
        $result->assertSessionHas('error');

        self::assertSame(0, $this->db->table('payroll_periods')->countAllResults());
        self::assertSame(0, $this->db->table('attendance_daily')->where('is_locked', 1)->countAllResults());
    }

    /**
     * HR tidak boleh memaksa kunci walaupun mengirim checkbox paksa.
     */
    public function testHrCannotForceLock(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING');

        $result = $this->postWithCsrf(
            'calculate/lock',
            [
                'period_start' => '2026-12-01',
                'period_end'   => '2026-12-03',
                'lock_note'    => 'Disetujui HR',
                'force'        => '1',
            ],
            $this->authSession('hr'),
        );

        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('payroll_periods')->countAllResults());
    }

    /**
     * Admin dapat memaksa kunci dengan catatan, lalu membuka kuncinya.
     */
    public function testAdminForceLockAndUnlock(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'PENDING');

        $locked = $this->postWithCsrf(
            'calculate/lock',
            [
                'period_start' => '2026-12-01',
                'period_end'   => '2026-12-03',
                'lock_note'    => 'Disetujui admin',
                'force'        => '1',
            ],
            $this->authSession('admin'),
        );

        $locked->assertRedirectTo('calculate?period_start=2026-12-01&period_end=2026-12-03');
        $locked->assertSessionHas('success');

        $period = $this->db->table('payroll_periods')->get(1)->getRowArray();
        self::assertNotNull($period);
        self::assertNotNull($period['locked_at']);
        self::assertSame(self::ADMIN_ID, (int) $period['locked_by']);
        self::assertSame(1, $this->db->table('attendance_daily')->where('is_locked', 1)->countAllResults());

        $unlocked = $this->postWithCsrf(
            'calculate/unlock/' . (int) $period['id'],
            [],
            $this->authSession('admin'),
        );

        $unlocked->assertRedirectTo('calculate');
        $unlocked->assertSessionHas('success');

        $reloaded = $this->db->table('payroll_periods')->where('id', (int) $period['id'])->get(1)->getRowArray();
        self::assertNotNull($reloaded);
        self::assertNull($reloaded['locked_at']);
        self::assertSame(0, $this->db->table('attendance_daily')->where('is_locked', 1)->countAllResults());
    }

    /**
     * HR tidak dapat mengakses route buka kunci yang khusus admin.
     */
    public function testHrCannotUnlockPeriod(): void
    {
        $this->insertAttendance(1, '2026-12-01', 'HADIR');
        $this->postWithCsrf(
            'calculate/lock',
            [
                'period_start' => '2026-12-01',
                'period_end'   => '2026-12-03',
            ],
            $this->authSession('admin'),
        );

        $periodId = (int) $this->db->table('payroll_periods')->get(1)->getRowArray()['id'];

        $this->postWithCsrf(
            'calculate/unlock/' . $periodId,
            [],
            $this->authSession('hr'),
        )->assertStatus(403);
    }

    /**
     * Enqueue mengalihkan dengan flag autoprocess agar UI memulai proses.
     */
    public function testEnqueueRedirectsWithAutoprocessFlag(): void
    {
        $result = $this->postWithCsrf(
            'calculate/enqueue',
            [
                'period_start'  => '2026-12-01',
                'period_end'    => '2026-12-01',
                'department_id' => '1',
            ],
            $this->authSession('hr'),
        );

        $result->assertRedirectTo('calculate?period_start=2026-12-01&period_end=2026-12-01&autoprocess=1&department=1');
    }

    /**
     * Endpoint proses mengembalikan done saat antrian kosong.
     */
    public function testProcessReturnsDoneWhenQueueIsEmpty(): void
    {
        $result = $this->postWithCsrf('calculate/process', ['limit' => '50'], $this->authSession('hr'));

        $result->assertStatus(200);
        $payload = json_decode($result->getJSON(), true);
        self::assertIsArray($payload);
        self::assertTrue((bool) ($payload['ok'] ?? false));
        self::assertTrue((bool) ($payload['done'] ?? false));
        self::assertSame(0, (int) ($payload['remaining'] ?? -1));
        self::assertSame(0, (int) ($payload['processed'] ?? -1));
    }

    /**
     * Endpoint proses memproses satu batch dan mengurangi antrian.
     */
    public function testProcessConsumesQueueBatch(): void
    {
        // Pegawai 3 nonaktif: processPair akan melewati (skipped) lalu baris antrian dihapus.
        $this->db->table('calculation_queue')->insert([
            'employee_id' => 3,
            'work_date'   => '2026-12-01',
            'reason'      => 'manual',
            'created_at'  => self::NOW,
        ]);

        $result = $this->postWithCsrf('calculate/process', ['limit' => '50'], $this->authSession('admin'));

        $result->assertStatus(200);
        $payload = json_decode($result->getJSON(), true);
        self::assertIsArray($payload);
        self::assertTrue((bool) ($payload['ok'] ?? false));
        self::assertTrue((bool) ($payload['done'] ?? false));
        self::assertSame(0, (int) ($payload['remaining'] ?? -1));
        self::assertSame(1, (int) ($payload['processed'] ?? 0));
        self::assertSame(0, (int) ($payload['written'] ?? -1));
        self::assertSame(1, (int) ($payload['skipped'] ?? 0));
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
        self::assertSame(1, $this->db->table('calculation_runs')->countAllResults());
    }

    /**
     * Enqueue menolak periode kosong, tanggal terbalik, atau rentang > MAX_DAYS.
     */
    public function testEnqueueRejectsInvalidOrExceedingPeriod(): void
    {
        $cases = [
            'kosong'        => ['period_start' => '', 'period_end' => ''],
            'terbalik'      => ['period_start' => '2026-12-10', 'period_end' => '2026-12-01'],
            'melebihi_31hr' => ['period_start' => '2026-11-01', 'period_end' => '2026-12-15'],
            'format_salah'  => ['period_start' => '01-12-2026', 'period_end' => '2026-12-05'],
        ];

        foreach ($cases as $label => $period) {
            $result = $this->postWithCsrf(
                'calculate/enqueue',
                $period + ['department_id' => '1'],
                $this->authSession('hr'),
            );

            $result->assertRedirect();
            $location = $result->response()->getHeaderLine('Location');
            self::assertStringNotContainsString('autoprocess=1', $location, $label);
            self::assertSame(0, $this->db->table('calculation_queue')->countAllResults(), $label);
        }
    }

    /**
     * Proses batch mengembalikan token CSRF terbaru dan mencatat username pemicu.
     */
    public function testProcessReturnsFreshCsrfHashAndRecordsTriggeredBy(): void
    {
        $tokenBefore = csrf_hash();
        $this->withSession(['csrf_test_name' => $tokenBefore]);

        $session = $this->authSession('hr') + ['csrf_test_name' => $tokenBefore];
        $this->db->table('calculation_queue')->insert([
            'employee_id' => 3,
            'work_date'   => '2026-12-01',
            'reason'      => 'manual',
            'created_at'  => self::NOW,
        ]);

        $result = $this->postWithCsrf('calculate/process', ['limit' => '200'], $session);
        $result->assertStatus(200);

        $payload = json_decode($result->getJSON(), true);
        self::assertIsArray($payload);
        self::assertTrue((bool) ($payload['ok'] ?? false));
        self::assertArrayHasKey('csrf_hash', $payload);
        self::assertIsString($payload['csrf_hash']);
        self::assertNotSame('', $payload['csrf_hash']);
        self::assertNotSame($tokenBefore, $payload['csrf_hash']);
        self::assertSame(csrf_hash(), $payload['csrf_hash']);

        $run = $this->db->table('calculation_runs')->get(1)->getRowArray();
        self::assertIsArray($run);
        self::assertSame('hr', (string) $run['triggered_by']);

        // Token hasil rotasi dapat dipakai ulang untuk request berikutnya tanpa 403.
        $nextSession = $this->authSession('hr') + ['csrf_test_name' => $payload['csrf_hash']];
        $next        = $this->withSession($nextSession)
            ->post('calculate/process', ['limit' => '200', 'csrf_test_name' => $payload['csrf_hash']]);
        $next->assertStatus(200);
        $nextPayload = json_decode($next->getJSON(), true);
        self::assertIsArray($nextPayload);
        self::assertTrue((bool) ($nextPayload['done'] ?? false));
    }

    /**
     * Role di luar admin/HR tidak boleh memproses antrian lewat endpoint web.
     */
    public function testProcessForbiddenForSupervisor(): void
    {
        $this->postWithCsrf('calculate/process', ['limit' => '50'], $this->authSession('supervisor'))
            ->assertStatus(403);
    }

    /**
     * Guest tidak boleh memanggil endpoint proses antrian.
     */
    public function testProcessRequiresAuthentication(): void
    {
        $token = csrf_hash();

        $this->withSession(['csrf_test_name' => $token])
            ->post('calculate/process', ['limit' => '10', 'csrf_test_name' => $token])
            ->assertRedirectTo('/login');
    }

    /**
     * Mengirim POST beserta token CSRF yang sah.
     *
     * @param string               $path    tujuan request
     * @param array<string, mixed> $data    data form tanpa token CSRF
     * @param array<string, mixed> $session nilai sesi awal
     *
     * @return TestResponse respons hasil request
     */
    private function postWithCsrf(string $path, array $data, array $session): TestResponse
    {
        $token = csrf_hash();

        $data['csrf_test_name']    = $token;
        $session['csrf_test_name'] = $token;

        return $this->withSession($session)->post($path, $data);
    }

    /**
     * Mengirim GET dengan sesi pengguna tertentu.
     *
     * @param string $path path tujuan
     * @param string $role role pengguna uji
     *
     * @return TestResponse respons hasil request
     */
    private function getWithSession(string $path, string $role): TestResponse
    {
        return $this->withSession($this->authSession($role))->get($path);
    }

    /**
     * Membuat isi sesi pengguna yang sudah login.
     *
     * @param string $role role pengguna uji
     *
     * @return array<string, mixed> data sesi pengguna
     */
    private function authSession(string $role): array
    {
        $id = match ($role) {
            'admin'      => self::ADMIN_ID,
            'hr'         => self::HR_ID,
            default      => 3,
        };

        return [
            AuthService::SESSION_KEY => [
                'id'                   => $id,
                'username'             => $role,
                'name'                 => ucfirst($role) . ' Uji',
                'role'                 => $role,
                'department_id'        => null,
                'must_change_password' => false,
            ],
        ];
    }

    /**
     * Mengambil baris `attendance_daily` satu pasangan.
     *
     * @param int    $employeeId ID pegawai
     * @param string $workDate   tanggal kerja `Y-m-d`
     *
     * @return array<string, mixed>|null baris hasil kalkulasi, atau null
     */
    private function attendanceRow(int $employeeId, string $workDate): ?array
    {
        $row = $this->db->table('attendance_daily')
            ->where('employee_id', $employeeId)
            ->where('work_date', $workDate)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Membuat baris pegawai uji.
     *
     * @param int    $id           ID pegawai
     * @param string $employeeNo   nomor pegawai
     * @param string $pin          PIN mesin
     * @param string $status       status pegawai
     * @param int    $departmentId ID departemen
     *
     * @return array<string, mixed> baris siap insert
     */
    private function employeeRow(int $id, string $employeeNo, string $pin, string $status, int $departmentId): array
    {
        return [
            'id'            => $id,
            'employee_no'   => $employeeNo,
            'pin'           => $pin,
            'name'          => 'Pegawai ' . $employeeNo,
            'department_id' => $departmentId,
            'join_date'     => '2025-01-01',
            'resign_date'   => null,
            'status'        => $status,
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Membuat baris pengguna uji.
     *
     * @param int    $id       ID pengguna
     * @param string $username nama pengguna
     * @param string $role     role pengguna
     *
     * @return array<string, mixed> baris siap insert
     */
    private function userRow(int $id, string $username, string $role): array
    {
        return [
            'id'            => $id,
            'username'      => $username,
            'password_hash' => 'x',
            'name'          => ucfirst($role) . ' Uji',
            'role'          => $role,
            'department_id' => null,
            'is_active'     => 1,
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Menyisipkan baris kehadiran dengan status tertentu.
     *
     * @param int    $employeeId ID pegawai
     * @param string $workDate   tanggal kerja `Y-m-d`
     * @param string $status     status kehadiran
     * @param int    $isLocked   penanda terkunci (0/1)
     */
    private function insertAttendance(int $employeeId, string $workDate, string $status, int $isLocked = 0): void
    {
        $this->db->table('attendance_daily')->insert([
            'employee_id'   => $employeeId,
            'work_date'     => $workDate,
            'status'        => $status,
            'is_locked'     => $isLocked,
            'calculated_at' => self::NOW,
            'created_at'    => self::NOW,
        ]);
    }
}
