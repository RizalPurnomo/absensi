<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * Menguji master jenis exception, pengajuan, approval, dan pembatasan
 * departemen supervisor (T-013).
 *
 * Fixture sengaja mencakup dua departemen, exception approved seharian dan
 * parsial, serta pengajuan pending yang bertumpang tindih agar aturan overlap
 * dan wewenang supervisor teruji.
 *
 * @internal
 */
final class ExceptionControllerTest extends CIUnitTestCase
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
    private const NOW = '2026-11-01 00:00:00';

    /**
     * Menyiapkan departemen, pegawai, pengguna, jenis, dan pengajuan exception.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->table('departments')->insertBatch([
            [
                'id'         => 1,
                'parent_id'  => null,
                'code'       => 'OPS',
                'name'       => 'Operasional',
                'created_at' => self::NOW,
            ],
            [
                'id'         => 2,
                'parent_id'  => null,
                'code'       => 'HRD',
                'name'       => 'SDM',
                'created_at' => self::NOW,
            ],
        ]);

        $this->db->table('employees')->insertBatch([
            [
                'id'            => 5,
                'employee_no'   => 'E005',
                'pin'           => '1005',
                'name'          => 'Andi Pratama',
                'department_id' => 1,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 6,
                'employee_no'   => 'E006',
                'pin'           => '1006',
                'name'          => 'Budi Santoso',
                'department_id' => 2,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 7,
                'employee_no'   => 'E007',
                'pin'           => '1007',
                'name'          => 'Cici Lestari',
                'department_id' => 1,
                'status'        => 'inactive',
                'created_at'    => self::NOW,
            ],
        ]);

        $this->db->table('users')->insertBatch([
            [
                'id'            => 1,
                'username'      => 'admin',
                'password_hash' => 'x',
                'name'          => 'Admin Uji',
                'role'          => 'admin',
                'department_id' => null,
                'is_active'     => 1,
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 2,
                'username'      => 'spv',
                'password_hash' => 'x',
                'name'          => 'Supervisor Uji',
                'role'          => 'supervisor',
                'department_id' => 1,
                'is_active'     => 1,
                'created_at'    => self::NOW,
            ],
        ]);

        $this->db->table('exception_types')->insertBatch([
            [
                'id'                  => 1,
                'code'                => 'SAKIT',
                'name'                => 'Sakit',
                'counts_as_present'   => 0,
                'is_paid'             => 1,
                'requires_attachment' => 1,
                'is_active'           => 1,
                'created_at'          => self::NOW,
            ],
            [
                'id'                  => 2,
                'code'                => 'IZIN',
                'name'                => 'Izin',
                'counts_as_present'   => 0,
                'is_paid'             => 0,
                'requires_attachment' => 0,
                'is_active'           => 1,
                'created_at'          => self::NOW,
            ],
            [
                'id'                  => 3,
                'code'                => 'CUTI',
                'name'                => 'Cuti',
                'counts_as_present'   => 0,
                'is_paid'             => 1,
                'requires_attachment' => 0,
                'is_active'           => 0,
                'created_at'          => self::NOW,
            ],
        ]);

        $this->db->table('employee_exceptions')->insertBatch([
            $this->exceptionRow(10, 5, 1, '2026-12-01', '2026-12-02', null, null, 'approved'),
            $this->exceptionRow(11, 5, 1, '2026-12-05', '2026-12-05', '09:00:00', '11:00:00', 'approved'),
            $this->exceptionRow(12, 6, 1, '2026-12-01', '2026-12-01', null, null, 'pending'),
            $this->exceptionRow(13, 5, 1, '2026-12-02', '2026-12-02', null, null, 'pending'),
            $this->exceptionRow(14, 5, 1, '2026-12-20', '2026-12-20', '09:00:00', '10:00:00', 'approved'),
            $this->exceptionRow(15, 5, 1, '2026-12-21', '2026-12-21', null, null, 'pending'),
        ]);
    }

    /**
     * Memastikan tamu dialihkan, role asing ditolak, dan supervisor diterima.
     */
    public function testIndexAccessByRole(): void
    {
        $this->get('exceptions')->assertRedirectTo('/login');
        $this->getWithSession('exceptions', 'staff')->assertStatus(403);
        $this->getWithSession('exceptions', 'hr')->assertStatus(200);
        $this->getWithSession('exceptions', 'supervisor', 1)->assertStatus(200);
    }

    /**
     * Memastikan supervisor hanya melihat pengajuan departemennya.
     */
    public function testSupervisorOnlySeesOwnDepartment(): void
    {
        $supervisor = $this->getWithSession('exceptions', 'supervisor', 1);

        $supervisor->assertStatus(200);
        $supervisor->assertSee('Andi Pratama');
        $supervisor->assertDontSee('Budi Santoso');

        $admin = $this->getWithSession('exceptions', 'admin');

        $admin->assertStatus(200);
        $admin->assertSee('Andi Pratama');
        $admin->assertSee('Budi Santoso');
    }

    /**
     * Memastikan supervisor tidak dapat membuka pengajuan departemen lain.
     */
    public function testSupervisorCannotEditOtherDepartmentException(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->getWithSession('exceptions/12/edit', 'supervisor', 1);
    }

    /**
     * Memastikan pengajuan seharian baru tersimpan pending tanpa antrian.
     */
    public function testCreatingFullDayExceptionSavesPending(): void
    {
        $result = $this->postWithCsrf(
            'exceptions',
            $this->payload([
                'start_date' => '2027-01-10',
                'end_date'   => '2027-01-12',
                'reason'     => 'Keperluan keluarga',
            ]),
            $this->authSession('hr'),
        );

        $result->assertRedirectTo('/exceptions');
        $result->assertSessionHas('success');

        $row = $this->db->table('employee_exceptions')
            ->where('employee_id', 5)
            ->where('start_date', '2027-01-10')
            ->get()
            ->getRowArray();

        $this->assertNotNull($row);
        $this->assertSame('pending', $row['status']);
        $this->assertNull($row['start_time']);
        $this->assertNull($row['end_time']);
        $this->assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan pengajuan parsial wajib satu hari dan mengisi kedua jam.
     */
    public function testCreatingPartialExceptionValidatesDayAndTimes(): void
    {
        $multiDay = $this->postWithCsrf(
            'exceptions',
            $this->payload([
                'start_date' => '2027-02-01',
                'end_date'   => '2027-02-02',
                'start_time' => '09:00',
                'end_time'   => '11:00',
            ]),
            $this->authSession('admin'),
        );

        $multiDay->assertRedirectTo('/exceptions/new');
        $multiDay->assertSessionHas('error');

        $missingTime = $this->postWithCsrf(
            'exceptions',
            $this->payload([
                'start_date' => '2027-02-03',
                'end_date'   => '2027-02-03',
                'start_time' => '09:00',
            ]),
            $this->authSession('admin'),
        );

        $missingTime->assertRedirectTo('/exceptions/new');
        $missingTime->assertSessionHas('error');

        $this->assertSame(0, $this->db->table('employee_exceptions')
            ->where('start_date >=', '2027-02-01')
            ->countAllResults());
    }

    /**
     * Memastikan pengajuan baru ditolak bila bertumpang tindih dengan approved lain.
     */
    public function testCreatingOverlappingApprovedExceptionIsRejected(): void
    {
        $result = $this->postWithCsrf(
            'exceptions',
            $this->payload([
                'start_date' => '2026-12-02',
                'end_date'   => '2026-12-02',
            ]),
            $this->authSession('admin'),
        );

        $result->assertRedirectTo('/exceptions/new');
        $result->assertSessionHas('error');
        $this->assertSame(1, $this->db->table('employee_exceptions')
            ->where('start_date', '2026-12-02')
            ->where('employee_id', 5)
            ->countAllResults());
    }

    /**
     * Memastikan exception parsial yang hanya bersinggungan di batas tetap sah.
     */
    public function testPartialExceptionAllowsTouchingBoundary(): void
    {
        $saved = $this->postWithCsrf(
            'exceptions',
            $this->payload([
                'start_date' => '2026-12-20',
                'end_date'   => '2026-12-20',
                'start_time' => '10:00',
                'end_time'   => '11:00',
            ]),
            $this->authSession('admin'),
        );

        $saved->assertRedirectTo('/exceptions');
        $saved->assertSessionHas('success');

        $overlap = $this->postWithCsrf(
            'exceptions',
            $this->payload([
                'start_date' => '2026-12-20',
                'end_date'   => '2026-12-20',
                'start_time' => '09:30',
                'end_time'   => '10:30',
            ]),
            $this->authSession('admin'),
        );

        $overlap->assertRedirectTo('/exceptions/new');
        $overlap->assertSessionHas('error');
    }

    /**
     * Memastikan approval mengisi pencatat dan mengantrekan seluruh hari.
     */
    public function testApprovalEnqueuesEveryDayAndRecordsApprover(): void
    {
        $result = $this->postWithCsrf(
            'exceptions/12/approve',
            [],
            $this->authSession('admin'),
        );

        $result->assertRedirectTo('/exceptions');
        $result->assertSessionHas('success');

        $row = $this->db->table('employee_exceptions')->where('id', 12)->get()->getRowArray();

        $this->assertSame('approved', $row['status']);
        $this->assertSame(1, (int) $row['approved_by']);
        $this->assertSame(['6|2026-12-01|exception'], $this->queuedRows());
    }

    /**
     * Memastikan pengajuan yang bertumpang tindih tidak dapat disetujui.
     */
    public function testApprovalRejectsOverlappingPendingException(): void
    {
        $result = $this->postWithCsrf(
            'exceptions/13/approve',
            [],
            $this->authSession('hr'),
        );

        $result->assertRedirectTo('/exceptions');
        $result->assertSessionHas('error');

        $row = $this->db->table('employee_exceptions')->where('id', 13)->get()->getRowArray();

        $this->assertSame('pending', $row['status']);
        $this->assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan supervisor dapat menolak pengajuan departemennya.
     */
    public function testSupervisorCanRejectOwnDepartmentException(): void
    {
        $result = $this->postWithCsrf(
            'exceptions/15/reject',
            [],
            $this->authSession('supervisor', 1),
        );

        $result->assertRedirectTo('/exceptions');
        $result->assertSessionHas('success');

        $row = $this->db->table('employee_exceptions')->where('id', 15)->get()->getRowArray();

        $this->assertSame('rejected', $row['status']);
        $this->assertNull($row['approved_by']);
    }

    /**
     * Memastikan supervisor tidak dapat mengajukan pegawai departemen lain.
     */
    public function testSupervisorCannotSubmitForOtherDepartment(): void
    {
        $result = $this->postWithCsrf(
            'exceptions',
            $this->payload([
                'employee_id' => '6',
                'start_date'  => '2027-03-01',
                'end_date'    => '2027-03-01',
            ]),
            $this->authSession('supervisor', 1),
        );

        $result->assertRedirectTo('/exceptions/new');
        $result->assertSessionHas('error');
        $this->assertSame(0, $this->db->table('employee_exceptions')
            ->where('start_date', '2027-03-01')
            ->countAllResults());
    }

    /**
     * Memastikan supervisor dapat mengajukan pegawai departemennya.
     */
    public function testSupervisorCanSubmitForOwnDepartment(): void
    {
        $result = $this->postWithCsrf(
            'exceptions',
            $this->payload([
                'start_date' => '2027-03-02',
                'end_date'   => '2027-03-03',
            ]),
            $this->authSession('supervisor', 1),
        );

        $result->assertRedirectTo('/exceptions');
        $result->assertSessionHas('success');
        $this->assertSame(1, $this->db->table('employee_exceptions')
            ->where('start_date', '2027-03-02')
            ->countAllResults());
    }

    /**
     * Memastikan perubahan pengajuan approved mengantrekan tanggal lama dan baru.
     */
    public function testUpdatingApprovedExceptionEnqueuesOldAndNewDates(): void
    {
        $result = $this->postWithCsrf(
            'exceptions/10',
            $this->payload([
                'start_date' => '2026-12-03',
                'end_date'   => '2026-12-04',
            ]),
            $this->authSession('admin'),
        );

        $result->assertRedirectTo('/exceptions');
        $result->assertSessionHas('success');
        $this->assertSame([
            '5|2026-12-01|exception',
            '5|2026-12-02|exception',
            '5|2026-12-03|exception',
            '5|2026-12-04|exception',
        ], $this->queuedRows());
    }

    /**
     * Memastikan penolakan exception yang sebelumnya approved meng-enqueue
     * seluruh hari terdampak agar status kehadirannya dihitung ulang.
     */
    public function testRejectingApprovedExceptionEnqueuesEveryDay(): void
    {
        $result = $this->postWithCsrf(
            'exceptions/10/reject',
            [],
            $this->authSession('admin'),
        );

        $result->assertRedirectTo('/exceptions');
        $result->assertSessionHas('success');

        $row = $this->db->table('employee_exceptions')->where('id', 10)->get()->getRowArray();

        $this->assertSame('rejected', $row['status']);
        $this->assertSame([
            '5|2026-12-01|exception',
            '5|2026-12-02|exception',
        ], $this->queuedRows());
    }

    /**
     * Memastikan penolakan pengajuan pending tidak memicu hitung ulang karena
     * status kehadirannya belum pernah terpengaruh.
     */
    public function testRejectingPendingExceptionDoesNotEnqueue(): void
    {
        $result = $this->postWithCsrf(
            'exceptions/12/reject',
            [],
            $this->authSession('admin'),
        );

        $result->assertRedirectTo('/exceptions');
        $result->assertSessionHas('success');
        $this->assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan penghapusan exception approved meng-enqueue seluruh hari
     * terdampak sebelum barisnya hilang.
     */
    public function testDeletingApprovedExceptionEnqueuesEveryDay(): void
    {
        $result = $this->postWithCsrf(
            'exceptions/10/delete',
            [],
            $this->authSession('admin'),
        );

        $result->assertRedirectTo('/exceptions');
        $result->assertSessionHas('success');
        $this->assertSame(0, $this->db->table('employee_exceptions')->where('id', 10)->countAllResults());
        $this->assertSame([
            '5|2026-12-01|exception',
            '5|2026-12-02|exception',
        ], $this->queuedRows());
    }

    /**
     * Memastikan penghapusan pengajuan pending tidak memicu hitung ulang.
     */
    public function testDeletingPendingExceptionDoesNotEnqueue(): void
    {
        $result = $this->postWithCsrf(
            'exceptions/12/delete',
            [],
            $this->authSession('admin'),
        );

        $result->assertRedirectTo('/exceptions');
        $result->assertSessionHas('success');
        $this->assertSame(0, $this->db->table('employee_exceptions')->where('id', 12)->countAllResults());
        $this->assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan master jenis exception hanya dapat dikelola admin dan HR.
     */
    public function testTypeManagementIsRestrictedToAdminAndHr(): void
    {
        $this->getWithSession('exceptions/types', 'supervisor', 1)->assertStatus(403);

        $admin = $this->getWithSession('exceptions/types', 'admin');

        $admin->assertStatus(200);
        $admin->assertSee('Sakit');
    }

    /**
     * Memastikan jenis baru tersimpan dan kode duplikat ditolak.
     */
    public function testCreatingExceptionTypeRejectsDuplicateCode(): void
    {
        $saved = $this->postWithCsrf(
            'exceptions/types',
            $this->typePayload(['code' => 'LEMBUR', 'name' => 'Lembur Khusus']),
            $this->authSession('admin'),
        );

        $saved->assertRedirectTo('/exceptions/types');
        $saved->assertSessionHas('success');
        $this->assertSame(1, $this->db->table('exception_types')->where('code', 'LEMBUR')->countAllResults());

        $duplicate = $this->postWithCsrf(
            'exceptions/types',
            $this->typePayload(['code' => 'SAKIT', 'name' => 'Sakit Lagi']),
            $this->authSession('admin'),
        );

        $duplicate->assertRedirectTo('/exceptions/types/new');
        $duplicate->assertSessionHas('error');
        $this->assertSame(1, $this->db->table('exception_types')->where('code', 'SAKIT')->countAllResults());
    }

    /**
     * Memastikan jenis yang sudah dipakai tidak dapat dihapus.
     */
    public function testDeletingUsedExceptionTypeIsRejected(): void
    {
        $result = $this->postWithCsrf(
            'exceptions/types/1/delete',
            [],
            $this->authSession('admin'),
        );

        $result->assertRedirectTo('/exceptions/types');
        $result->assertSessionHas('error');
        $this->assertSame(1, $this->db->table('exception_types')->where('id', 1)->countAllResults());
    }

    /**
     * Memastikan jenis yang belum dipakai dapat dihapus.
     */
    public function testDeletingUnusedExceptionTypeSucceeds(): void
    {
        $result = $this->postWithCsrf(
            'exceptions/types/3/delete',
            [],
            $this->authSession('admin'),
        );

        $result->assertRedirectTo('/exceptions/types');
        $result->assertSessionHas('success');
        $this->assertSame(0, $this->db->table('exception_types')->where('id', 3)->countAllResults());
    }

    /**
     * Memastikan status aktif jenis exception dapat diubah.
     */
    public function testSettingExceptionTypeStatus(): void
    {
        $deactivate = $this->postWithCsrf(
            'exceptions/types/1/deactivate',
            [],
            $this->authSession('hr'),
        );

        $deactivate->assertRedirectTo('/exceptions/types');
        $this->assertSame(0, (int) $this->db->table('exception_types')->where('id', 1)->get()->getRowArray()['is_active']);

        $activate = $this->postWithCsrf(
            'exceptions/types/3/activate',
            [],
            $this->authSession('hr'),
        );

        $activate->assertRedirectTo('/exceptions/types');
        $this->assertSame(1, (int) $this->db->table('exception_types')->where('id', 3)->get()->getRowArray()['is_active']);
    }

    /**
     * Menyusun data form pengajuan exception yang valid.
     *
     * @param array<string, string> $overrides nilai yang diganti
     *
     * @return array<string, string> data form lengkap
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'employee_id'       => '5',
            'exception_type_id' => '1',
            'start_date'        => '2027-01-10',
            'end_date'          => '2027-01-10',
            'start_time'        => '',
            'end_time'          => '',
            'reason'            => 'Keperluan keluarga',
        ], $overrides);
    }

    /**
     * Menyusun data form jenis exception yang valid.
     *
     * @param array<string, string> $overrides nilai yang diganti
     *
     * @return array<string, string> data form lengkap
     */
    private function typePayload(array $overrides = []): array
    {
        return array_merge([
            'code'                => 'BARU',
            'name'                => 'Jenis Baru',
            'counts_as_present'   => '0',
            'is_paid'             => '1',
            'requires_attachment' => '0',
            'is_active'           => '1',
        ], $overrides);
    }

    /**
     * Menyusun satu baris pengajuan exception untuk fixture.
     *
     * @param int         $id         ID pengajuan
     * @param int         $employeeId ID pegawai
     * @param int         $typeId     ID jenis exception
     * @param string      $startDate  tanggal mulai
     * @param string      $endDate    tanggal selesai
     * @param string|null $startTime  jam mulai parsial, atau null
     * @param string|null $endTime    jam selesai parsial, atau null
     * @param string      $status     status pengajuan
     *
     * @return array<string, mixed> baris siap insert
     */
    private function exceptionRow(
        int $id,
        int $employeeId,
        int $typeId,
        string $startDate,
        string $endDate,
        ?string $startTime,
        ?string $endTime,
        string $status,
    ): array {
        $isApproved = $status === 'approved';

        return [
            'id'                => $id,
            'employee_id'       => $employeeId,
            'exception_type_id' => $typeId,
            'start_date'        => $startDate,
            'end_date'          => $endDate,
            'start_time'        => $startTime,
            'end_time'          => $endTime,
            'reason'            => null,
            'attachment_path'   => null,
            'status'            => $status,
            'approved_by'       => $isApproved ? 1 : null,
            'approved_at'       => $isApproved ? self::NOW : null,
            'created_at'        => self::NOW,
            'updated_at'        => null,
        ];
    }

    /**
     * Mengambil isi antrian kalkulasi dalam bentuk `employee|date|reason`.
     *
     * @return list<string> baris antrian terurut tanggal lalu pegawai
     */
    private function queuedRows(): array
    {
        $rows = $this->db->table('calculation_queue')
            ->select('employee_id, work_date, reason')
            ->orderBy('work_date', 'ASC')
            ->orderBy('employee_id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): string => $row['employee_id'] . '|' . $row['work_date'] . '|' . $row['reason'],
            $rows,
        );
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
                'username'             => 'user',
                'name'                 => 'User Uji',
                'role'                 => $role,
                'department_id'        => $departmentId,
                'must_change_password' => false,
            ],
        ];
    }
}
