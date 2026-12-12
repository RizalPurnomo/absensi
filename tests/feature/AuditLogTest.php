<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Audit\AuditActor;
use App\Domain\Employee\EmployeeSaveResult;
use App\Domain\Employee\EmployeeStatusResult;
use App\Domain\ExceptionType\ExceptionTypeDeleteResult;
use App\Domain\ExceptionType\ExceptionTypeSaveResult;
use App\Domain\ExceptionType\ExceptionTypeStatusResult;
use App\Domain\Holiday\HolidayDeleteResult;
use App\Domain\Holiday\HolidaySaveResult;
use App\Domain\Schedule\PatternDeleteResult;
use App\Domain\Schedule\PatternSaveResult;
use App\Domain\Shift\ShiftDeleteResult;
use App\Domain\Shift\ShiftSaveResult;
use App\Domain\Shift\ShiftStatusResult;
use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use DateTimeImmutable;

/**
 * Menguji helper audit dan pencatatan perubahan master (acceptance T-027).
 *
 * Fixture memakai satu departemen, satu pegawai aktif, dan satu shift pagi.
 * Tes memeriksa pelaku (user + IP), aksi, serta nilai lama/baru pada
 * `audit_logs` setelah perubahan lewat controller maupun service.
 *
 * @internal
 */
final class AuditLogTest extends CIUnitTestCase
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

    /** ID pengguna pelaku pada sesi uji. */
    private const ACTOR_ID = 9;

    /** Alamat IP pelaku pada pemanggilan service langsung. */
    private const ACTOR_IP = '10.0.0.9';

    /**
     * Menyiapkan departemen, pegawai, dan shift untuk seluruh tes audit.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Services::injectMock('cache', new MockCache());

        $this->db->table('departments')->insertBatch([
            ['id' => 1, 'parent_id' => null, 'code' => 'OPS', 'name' => 'Operasional', 'created_at' => self::NOW],
            ['id' => 2, 'parent_id' => null, 'code' => 'FIN', 'name' => 'Keuangan', 'created_at' => self::NOW],
            ['id' => 3, 'parent_id' => null, 'code' => 'HRD', 'name' => 'SDM', 'created_at' => self::NOW],
            ['id' => 6, 'parent_id' => null, 'code' => 'EMPTY', 'name' => 'Departemen Kosong', 'created_at' => self::NOW],
        ]);

        $this->db->table('employees')->insertBatch([
            [
                'id'            => 5,
                'employee_no'   => 'E005',
                'pin'           => '1005',
                'nik'           => null,
                'name'          => 'Pegawai Lima',
                'department_id' => 1,
                'position'      => null,
                'join_date'     => '2020-01-01',
                'resign_date'   => null,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 6,
                'employee_no'   => 'E006',
                'pin'           => '1006',
                'nik'           => null,
                'name'          => 'Pegawai Enam',
                'department_id' => 2,
                'position'      => null,
                'join_date'     => '2020-01-01',
                'resign_date'   => null,
                'status'        => 'inactive',
                'created_at'    => self::NOW,
            ],
        ]);

        $this->db->table('shifts')->insert([
            'id'                        => 1,
            'code'                      => 'PAGI',
            'name'                      => 'Shift Pagi',
            'start_time'                => '08:00:00',
            'end_time'                  => '16:00:00',
            'is_overnight'              => 0,
            'checkin_open_before_min'   => 180,
            'checkout_close_after_min'  => 360,
            'late_tolerance_min'        => 10,
            'early_leave_tolerance_min' => 0,
            'break_start'               => '12:00:00',
            'break_duration_min'        => 60,
            'min_work_min'              => 0,
            'overtime_min_min'          => 30,
            'overtime_step_min'         => 30,
            'is_active'                 => 1,
            'created_at'                => self::NOW,
        ]);
    }

    /**
     * Perubahan departemen lewat controller mencatat pelaku dan nilai lama/baru.
     */
    public function testDepartmentCrudThroughControllerWritesAudit(): void
    {
        $create = $this->postWithCsrf('departments', [
            'code'             => 'IT',
            'name'             => 'Teknologi Informasi',
            'parent_id'        => '1',
            'head_employee_id' => '5',
        ], $this->authSession('admin'));

        $create->assertRedirectTo('/departments');

        $department = $this->db->table('departments')->where('code', 'IT')->get()->getRowArray();
        self::assertIsArray($department);

        $created = $this->latestAudit('departments_create');
        self::assertSame('departments', (string) $created['entity']);
        self::assertSame((string) $department['id'], (string) $created['entity_id']);
        self::assertSame(self::ACTOR_ID, (int) $created['user_id']);
        self::assertSame('0.0.0.0', (string) $created['ip_address']);
        self::assertNull($created['old_values']);

        $createdValues = $this->decode((string) $created['new_values']);
        self::assertSame('IT', (string) $createdValues['code']);
        self::assertSame('Teknologi Informasi', (string) $createdValues['name']);

        $update = $this->postWithCsrf('departments/3', [
            'code'             => 'HRD2',
            'name'             => 'SDM Baru',
            'parent_id'        => '',
            'head_employee_id' => '',
        ], $this->authSession('admin'));

        $update->assertRedirectTo('/departments');

        $updated = $this->latestAudit('departments_update');
        self::assertSame('3', (string) $updated['entity_id']);
        self::assertSame(self::ACTOR_ID, (int) $updated['user_id']);

        $oldValues = $this->decode((string) $updated['old_values']);
        $newValues = $this->decode((string) $updated['new_values']);
        self::assertSame('HRD', (string) $oldValues['code']);
        self::assertSame('HRD2', (string) $newValues['code']);
        self::assertSame('SDM', (string) $oldValues['name']);
        self::assertSame('SDM Baru', (string) $newValues['name']);

        $delete = $this->postWithCsrf('departments/6/delete', [], $this->authSession('admin'));

        $delete->assertRedirectTo('/departments');

        $deleted = $this->latestAudit('departments_delete');
        self::assertSame('6', (string) $deleted['entity_id']);
        self::assertSame(self::ACTOR_ID, (int) $deleted['user_id']);
        self::assertNull($deleted['new_values']);

        $deletedValues = $this->decode((string) $deleted['old_values']);
        self::assertSame('EMPTY', (string) $deletedValues['code']);
        self::assertSame('Departemen Kosong', (string) $deletedValues['name']);
    }

    /**
     * Pegawai mencatat audit saat dibuat, diubah, dan statusnya diganti.
     */
    public function testEmployeeServiceWritesCreateUpdateAndStatusAudit(): void
    {
        $service = Services::employeeService(false);
        $actor   = $this->actor();

        $create = $service->create([
            'employee_no'   => 'E900',
            'pin'           => '9001',
            'nik'           => '',
            'name'          => 'Pegawai Baru',
            'department_id' => '1',
            'position'      => '',
            'join_date'     => '2026-01-01',
            'resign_date'   => '',
        ], $this->now(), $actor);

        self::assertSame(EmployeeSaveResult::Saved, $create);

        $employee = $this->db->table('employees')->where('employee_no', 'E900')->get()->getRowArray();
        self::assertIsArray($employee);

        $created = $this->latestAudit('employees_create');
        self::assertSame((string) $employee['id'], (string) $created['entity_id']);
        self::assertSame(self::ACTOR_ID, (int) $created['user_id']);
        self::assertSame(self::ACTOR_IP, (string) $created['ip_address']);

        $createdValues = $this->decode((string) $created['new_values']);
        self::assertSame('E900', (string) $createdValues['employee_no']);
        self::assertSame('active', (string) $createdValues['status']);

        $update = $service->update((int) $employee['id'], [
            'employee_no'   => 'E900',
            'pin'           => '9001',
            'nik'           => '',
            'name'          => 'Pegawai Diubah',
            'department_id' => '1',
            'position'      => '',
            'join_date'     => '2026-01-01',
            'resign_date'   => '',
        ], $this->now(), $actor);

        self::assertSame(EmployeeSaveResult::Saved, $update);

        $updated = $this->latestAudit('employees_update');
        $oldName = $this->decode((string) $updated['old_values']);
        $newName = $this->decode((string) $updated['new_values']);
        self::assertSame('Pegawai Baru', (string) $oldName['name']);
        self::assertSame('Pegawai Diubah', (string) $newName['name']);

        $status = $service->setStatus((int) $employee['id'], false, $this->now(), $actor);

        self::assertSame(EmployeeStatusResult::Updated, $status);

        $statusAudit = $this->latestAudit('employees_update');
        $oldStatus   = $this->decode((string) $statusAudit['old_values']);
        $newStatus   = $this->decode((string) $statusAudit['new_values']);
        self::assertSame('active', (string) $oldStatus['status']);
        self::assertSame('inactive', (string) $newStatus['status']);
    }

    /**
     * Shift mencatat audit saat dibuat, diubah, dinonaktifkan, dan dihapus.
     */
    public function testShiftServiceWritesLifecycleAudit(): void
    {
        $service = Services::shiftService(false);
        $actor   = $this->actor();

        $payload = $this->shiftPayload('SORE', 'Shift Sore');

        self::assertSame(ShiftSaveResult::Saved, $service->create($payload, $this->now(), $actor));

        $shift = $this->db->table('shifts')->where('code', 'SORE')->get()->getRowArray();
        self::assertIsArray($shift);

        $created = $this->latestAudit('shifts_create');
        self::assertSame((string) $shift['id'], (string) $created['entity_id']);

        $updatePayload = $this->shiftPayload('SORE', 'Shift Sore Baru');

        self::assertSame(
            ShiftSaveResult::Saved,
            $service->update((int) $shift['id'], $updatePayload, $this->now(), $actor),
        );

        $updated = $this->latestAudit('shifts_update');
        $newName = $this->decode((string) $updated['new_values']);
        self::assertSame('Shift Sore Baru', (string) $newName['name']);
        self::assertArrayNotHasKey('start_time', $newName);

        self::assertSame(
            ShiftStatusResult::Updated,
            $service->setStatus((int) $shift['id'], false, $this->now(), $actor),
        );

        $statusAudit = $this->latestAudit('shifts_update');
        $newStatus   = $this->decode((string) $statusAudit['new_values']);
        self::assertSame(0, (int) $newStatus['is_active']);

        self::assertSame(
            ShiftDeleteResult::Deleted,
            $service->delete((int) $shift['id'], $this->now(), $actor),
        );

        $deleted = $this->latestAudit('shifts_delete');
        $deletedValues = $this->decode((string) $deleted['old_values']);
        self::assertSame('SORE', (string) $deletedValues['code']);
    }

    /**
     * Hari libur mencatat audit saat dibuat, diubah, dan dihapus.
     */
    public function testHolidayServiceWritesLifecycleAudit(): void
    {
        $service = Services::holidayService(false);
        $actor   = $this->actor();

        $create = $service->create([
            'holiday_date'  => '2026-12-25',
            'name'          => 'Natal',
            'type'          => 'national',
            'department_id' => '',
        ], $this->now(), $actor);

        self::assertSame(HolidaySaveResult::Saved, $create);

        $holiday = $this->db->table('holidays')->where('holiday_date', '2026-12-25')->get()->getRowArray();
        self::assertIsArray($holiday);

        self::assertSame((string) $holiday['id'], (string) $this->latestAudit('holidays_create')['entity_id']);

        $update = $service->update((int) $holiday['id'], [
            'holiday_date'  => '2026-12-26',
            'name'          => 'Natal Baru',
            'type'          => 'national',
            'department_id' => '',
        ], $this->now(), $actor);

        self::assertSame(HolidaySaveResult::Saved, $update);

        $updated  = $this->latestAudit('holidays_update');
        $oldDate  = $this->decode((string) $updated['old_values']);
        $newDate  = $this->decode((string) $updated['new_values']);
        self::assertSame('2026-12-25', (string) $oldDate['holiday_date']);
        self::assertSame('2026-12-26', (string) $newDate['holiday_date']);

        self::assertSame(
            HolidayDeleteResult::Deleted,
            $service->delete((int) $holiday['id'], $this->now(), $actor),
        );

        $deleted = $this->latestAudit('holidays_delete');
        $deletedValues = $this->decode((string) $deleted['old_values']);
        self::assertSame('2026-12-26', (string) $deletedValues['holiday_date']);
    }

    /**
     * Jenis exception mencatat audit saat dibuat, diubah, dinonaktifkan, dan dihapus.
     */
    public function testExceptionTypeServiceWritesLifecycleAudit(): void
    {
        $service = Services::exceptionTypeService(false);
        $actor   = $this->actor();

        $payload = [
            'code'                => 'SAKIT',
            'name'                => 'Sakit',
            'counts_as_present'   => '1',
            'is_paid'             => '',
            'requires_attachment' => '',
            'is_active'           => '1',
        ];

        self::assertSame(ExceptionTypeSaveResult::Saved, $service->create($payload, $this->now(), $actor));

        $type = $this->db->table('exception_types')->where('code', 'SAKIT')->get()->getRowArray();
        self::assertIsArray($type);

        $created = $this->latestAudit('exception_types_create');
        self::assertSame((string) $type['id'], (string) $created['entity_id']);

        $updatePayload        = $payload;
        $updatePayload['name'] = 'Sakit Baru';

        self::assertSame(
            ExceptionTypeSaveResult::Saved,
            $service->update((int) $type['id'], $updatePayload, $this->now(), $actor),
        );

        $updated = $this->latestAudit('exception_types_update');
        $newName = $this->decode((string) $updated['new_values']);
        self::assertSame('Sakit Baru', (string) $newName['name']);

        self::assertSame(
            ExceptionTypeStatusResult::Updated,
            $service->setStatus((int) $type['id'], false, $this->now(), $actor),
        );

        $statusAudit = $this->latestAudit('exception_types_update');
        $newStatus   = $this->decode((string) $statusAudit['new_values']);
        self::assertSame(0, (int) $newStatus['is_active']);

        self::assertSame(
            ExceptionTypeDeleteResult::Deleted,
            $service->delete((int) $type['id'], $this->now(), $actor),
        );

        $deleted = $this->latestAudit('exception_types_delete');
        $deletedValues = $this->decode((string) $deleted['old_values']);
        self::assertSame('SAKIT', (string) $deletedValues['code']);
    }

    /**
     * Pola jadwal mencatat audit saat dibuat, diubah, dan dihapus.
     */
    public function testSchedulePatternServiceWritesLifecycleAudit(): void
    {
        $service = Services::schedulePatternService(false);
        $actor   = $this->actor();

        $payload = [
            'employee_id'    => '5',
            'effective_from' => '2026-12-07',
            'effective_to'   => '',
            'cycle_days'     => '1',
            'days'           => [0 => '1'],
        ];

        self::assertSame(PatternSaveResult::Saved, $service->create($payload, $this->now(), $actor));

        $pattern = $this->db->table('schedule_patterns')->where('employee_id', 5)->get()->getRowArray();
        self::assertIsArray($pattern);

        $created = $this->latestAudit('schedule_patterns_create');
        self::assertSame((string) $pattern['id'], (string) $created['entity_id']);

        $createdValues = $this->decode((string) $created['new_values']);
        self::assertSame([1], array_values((array) $createdValues['days']));

        $updatePayload                  = $payload;
        $updatePayload['effective_to'] = '2026-12-31';
        $updatePayload['days']         = [0 => ''];

        self::assertSame(
            PatternSaveResult::Saved,
            $service->update((int) $pattern['id'], $updatePayload, $this->now(), $actor),
        );

        $updated   = $this->latestAudit('schedule_patterns_update');
        $oldValues = $this->decode((string) $updated['old_values']);
        $newValues = $this->decode((string) $updated['new_values']);
        self::assertNull($oldValues['effective_to']);
        self::assertSame('2026-12-31', (string) $newValues['effective_to']);
        self::assertSame([1], array_values((array) $oldValues['days']));
        self::assertSame([null], array_values((array) $newValues['days']));
        self::assertArrayNotHasKey('employee_id', $newValues);

        self::assertSame(
            PatternDeleteResult::Deleted,
            $service->delete((int) $pattern['id'], $this->now(), $actor),
        );

        $deleted = $this->latestAudit('schedule_patterns_delete');
        $deletedValues = $this->decode((string) $deleted['old_values']);
        self::assertSame('2026-12-07', (string) $deletedValues['effective_from']);
    }

    /**
     * Helper audit siap dipakai settings dan melewati update tanpa perubahan.
     */
    public function testAuditServiceSupportsSettingsAndSkipsNoOpUpdate(): void
    {
        $audit = Services::auditService(false);
        $actor = $this->actor();

        self::assertSame(
            ['old' => ['value' => 'UTC'], 'new' => ['value' => 'Asia/Jakarta']],
            $audit->diff(['value' => 'UTC'], ['value' => 'Asia/Jakarta']),
        );
        self::assertSame(
            ['old' => [], 'new' => []],
            $audit->diff(['is_active' => '1'], ['is_active' => 1]),
        );

        $audit->updated(
            'settings',
            'app_timezone',
            ['value' => 'UTC'],
            ['value' => 'Asia/Jakarta'],
            $actor,
            $this->now(),
        );

        $settings = $this->latestAudit('settings_update');
        self::assertSame('settings', (string) $settings['entity']);
        self::assertSame('app_timezone', (string) $settings['entity_id']);
        self::assertSame(self::ACTOR_ID, (int) $settings['user_id']);

        $oldValues = $this->decode((string) $settings['old_values']);
        $newValues = $this->decode((string) $settings['new_values']);
        self::assertSame('UTC', (string) $oldValues['value']);
        self::assertSame('Asia/Jakarta', (string) $newValues['value']);

        $before = $this->db->table('audit_logs')->countAllResults();

        $audit->updated(
            'settings',
            'app_timezone',
            ['value' => 'Asia/Jakarta'],
            ['value' => 'Asia/Jakarta'],
            $actor,
            $this->now(),
        );

        self::assertSame($before, $this->db->table('audit_logs')->countAllResults());
    }

    /**
     * Menyusun data form shift sore yang valid.
     *
     * @param string $code kode shift
     * @param string $name nama shift
     *
     * @return array<string, mixed> data form shift
     */
    private function shiftPayload(string $code, string $name): array
    {
        return [
            'code'                      => $code,
            'name'                      => $name,
            'start_time'                => '14:00',
            'end_time'                  => '22:00',
            'is_overnight'              => '',
            'checkin_open_before_min'   => '60',
            'checkout_close_after_min'  => '120',
            'late_tolerance_min'        => '5',
            'early_leave_tolerance_min' => '5',
            'break_start'               => '18:00',
            'break_duration_min'        => '30',
            'min_work_min'              => '0',
            'overtime_min_min'          => '30',
            'overtime_step_min'         => '30',
            'is_active'                 => '1',
        ];
    }

    /**
     * Mengambil baris audit terbaru untuk satu aksi.
     *
     * @param string $action nama aksi audit
     *
     * @return array<string, mixed> baris `audit_logs`
     */
    private function latestAudit(string $action): array
    {
        $row = $this->db->table('audit_logs')
            ->where('action', $action)
            ->orderBy('id', 'DESC')
            ->get(1)
            ->getRowArray();

        self::assertIsArray($row, 'Audit ' . $action . ' tidak ditemukan.');

        return $row;
    }

    /**
     * Mengurai kolom JSON audit menjadi array.
     *
     * @param string $json isi kolom `old_values` atau `new_values`
     *
     * @return array<array-key, mixed> nilai hasil penguraian
     */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Membuat pelaku audit untuk pemanggilan service langsung.
     *
     * @return AuditActor pelaku dengan ID dan IP uji
     */
    private function actor(): AuditActor
    {
        return new AuditActor(self::ACTOR_ID, self::ACTOR_IP);
    }

    /**
     * Membuat waktu acuan data uji.
     *
     * @return DateTimeImmutable waktu `2026-12-01 00:00:00`
     */
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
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
     * Membuat isi sesi pengguna yang sudah login.
     *
     * @param string $role role pengguna uji
     *
     * @return array<string, mixed> data sesi pengguna
     */
    private function authSession(string $role): array
    {
        return [
            AuthService::SESSION_KEY => [
                'id'                   => self::ACTOR_ID,
                'username'             => 'auditor',
                'name'                 => 'Auditor Uji',
                'role'                 => $role,
                'department_id'        => null,
                'must_change_password' => false,
            ],
        ];
    }
}
