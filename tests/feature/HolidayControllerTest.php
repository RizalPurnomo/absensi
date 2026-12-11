<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use App\Services\CalculationService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * Menguji kalender libur dan pemicu hitung ulang pegawai terdampak (T-011).
 *
 * Fixture pegawai sengaja mencakup pegawai nonaktif, pegawai yang belum masuk,
 * dan pegawai yang sudah resign agar penentuan "terdampak" teruji.
 *
 * @internal
 */
final class HolidayControllerTest extends CIUnitTestCase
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
     * Menyiapkan departemen, pegawai, dan hari libur uji.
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
                'join_date'     => '2025-01-01',
                'resign_date'   => null,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 6,
                'employee_no'   => 'E006',
                'pin'           => '1006',
                'name'          => 'Budi Santoso',
                'department_id' => 2,
                'join_date'     => '2026-01-01',
                'resign_date'   => null,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 7,
                'employee_no'   => 'E007',
                'pin'           => '1007',
                'name'          => 'Cici Lestari',
                'department_id' => 1,
                'join_date'     => '2025-01-01',
                'resign_date'   => null,
                'status'        => 'inactive',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 8,
                'employee_no'   => 'E008',
                'pin'           => '1008',
                'name'          => 'Dedi Kurniawan',
                'department_id' => 1,
                'join_date'     => '2026-06-01',
                'resign_date'   => null,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 9,
                'employee_no'   => 'E009',
                'pin'           => '1009',
                'name'          => 'Eka Saputra',
                'department_id' => 1,
                'join_date'     => '2025-01-01',
                'resign_date'   => '2026-04-30',
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 10,
                'employee_no'   => 'E010',
                'pin'           => '1010',
                'name'          => 'Fajar Nugroho',
                'department_id' => 1,
                'join_date'     => null,
                'resign_date'   => null,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
        ]);

        $this->db->table('holidays')->insertBatch([
            [
                'id'            => 1,
                'holiday_date'  => '2026-12-25',
                'name'          => 'Hari Natal',
                'type'          => 'national',
                'department_id' => null,
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 2,
                'holiday_date'  => '2026-12-25',
                'name'          => 'Cuti Perusahaan SDM',
                'type'          => 'company',
                'department_id' => 2,
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 3,
                'holiday_date'  => '2027-01-01',
                'name'          => 'Tahun Baru',
                'type'          => 'national',
                'department_id' => null,
                'created_at'    => self::NOW,
            ],
        ]);
    }

    /**
     * Memastikan tamu diarahkan ke halaman login.
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('holidays')->assertRedirectTo('/login');
    }

    /**
     * Memastikan hanya admin dan HR yang boleh mengakses kalender libur.
     */
    public function testOnlyAdminAndHrCanAccess(): void
    {
        $this->getWithSession('holidays', 'supervisor')->assertStatus(403);
        $this->getWithSession('holidays', 'admin')->assertStatus(200);
        $this->getWithSession('holidays', 'hr')->assertStatus(200);
    }

    /**
     * Memastikan daftar, pencarian, dan filter jenis/lingkup/tahun bekerja.
     */
    public function testIndexShowsHolidaysWithFilters(): void
    {
        $result = $this->getWithSession('holidays', 'admin');

        $result->assertStatus(200);
        $result->assertSee('Daftar hari libur');
        $result->assertSee('Hari Natal');
        $result->assertSee('Cuti Perusahaan SDM');
        $result->assertSee('3 hari libur ditemukan');

        $searched = $this->getWithSession('holidays?q=Natal', 'admin');
        $searched->assertStatus(200);
        $searched->assertSee('Hari Natal');
        $searched->assertDontSee('Tahun Baru');

        $byType = $this->getWithSession('holidays?type=company', 'hr');
        $byType->assertStatus(200);
        $byType->assertSee('Cuti Perusahaan SDM');
        $byType->assertDontSee('Hari Natal');

        $global = $this->getWithSession('holidays?scope=global', 'admin');
        $global->assertStatus(200);
        $global->assertSee('Hari Natal');
        $global->assertSee('Tahun Baru');
        $global->assertDontSee('Cuti Perusahaan SDM');

        $byDepartment = $this->getWithSession('holidays?scope=2', 'admin');
        $byDepartment->assertStatus(200);
        $byDepartment->assertSee('Cuti Perusahaan SDM');
        $byDepartment->assertDontSee('Hari Natal');

        $byYear = $this->getWithSession('holidays?year=2027', 'admin');
        $byYear->assertStatus(200);
        $byYear->assertSee('Tahun Baru');
        $byYear->assertDontSee('Hari Natal');
    }

    /**
     * Memastikan libur global meng-enqueue pegawai aktif yang masa kerjanya
     * mencakup tanggal tersebut, tanpa pegawai nonaktif.
     */
    public function testCreateGlobalHolidayEnqueuesAffectedEmployees(): void
    {
        $result = $this->postWithCsrf('holidays', [
            'holiday_date'  => '2026-05-01',
            'name'          => 'Hari Buruh',
            'type'          => 'national',
            'department_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/holidays');
        $result->assertSessionHas('success');

        $row = $this->db->table('holidays')->where('name', 'Hari Buruh')->get()->getRowArray();
        self::assertIsArray($row);
        self::assertNull($row['department_id']);

        self::assertSame([5, 6, 10], $this->queuedEmployeeIds('2026-05-01'));
        self::assertSame([CalculationService::REASON_HOLIDAY], $this->queuedReasons());
    }

    /**
     * Memastikan libur satu departemen hanya meng-enqueue pegawai departemen itu.
     */
    public function testCreateDepartmentHolidayEnqueuesOnlyThatDepartment(): void
    {
        $result = $this->postWithCsrf('holidays', [
            'holiday_date'  => '2026-05-01',
            'name'          => 'Libur Operasional',
            'type'          => 'company',
            'department_id' => '1',
        ], $this->authSession('hr'));

        $result->assertRedirectTo('/holidays');
        $result->assertSessionHas('success');

        self::assertSame([5, 10], $this->queuedEmployeeIds('2026-05-01'));
    }

    /**
     * Memastikan tanggal yang sama boleh dipakai untuk lingkup berbeda.
     */
    public function testSameDateDifferentScopeIsAllowed(): void
    {
        $result = $this->postWithCsrf('holidays', [
            'holiday_date'  => '2026-12-25',
            'name'          => 'Libur Operasional Natal',
            'type'          => 'company',
            'department_id' => '1',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/holidays');
        $result->assertSessionHas('success');
        self::assertSame(1, $this->db->table('holidays')->where([
            'holiday_date'  => '2026-12-25',
            'department_id' => 1,
        ])->countAllResults());
        self::assertSame([5, 8, 10], $this->queuedEmployeeIds('2026-12-25'));
    }

    /**
     * Memastikan duplikat tanggal + lingkup ditolak tanpa menulis antrian.
     */
    public function testCreateRejectsDuplicateDateAndScope(): void
    {
        $before = $this->db->table('holidays')->countAllResults();

        $result = $this->postWithCsrf('holidays', [
            'holiday_date'  => '2026-12-25',
            'name'          => 'Natal Ganda',
            'type'          => 'national',
            'department_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/holidays/new');
        $result->assertSessionHas('error');
        self::assertSame($before, $this->db->table('holidays')->countAllResults());
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan tanggal palsu ditolak validasi server.
     */
    public function testCreateRejectsInvalidDate(): void
    {
        $result = $this->postWithCsrf('holidays', [
            'holiday_date'  => '2026-02-31',
            'name'          => 'Tanggal Palsu',
            'type'          => 'national',
            'department_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/holidays/new');
        $result->assertSessionHas('errors');
        self::assertSame(0, $this->db->table('holidays')->where('name', 'Tanggal Palsu')->countAllResults());
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan jenis yang tidak dikenal ditolak validasi server.
     */
    public function testCreateRejectsInvalidType(): void
    {
        $result = $this->postWithCsrf('holidays', [
            'holiday_date'  => '2026-05-02',
            'name'          => 'Jenis Palsu',
            'type'          => 'unknown',
            'department_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/holidays/new');
        $result->assertSessionHas('errors');
        self::assertSame(0, $this->db->table('holidays')->where('name', 'Jenis Palsu')->countAllResults());
    }

    /**
     * Memastikan nama kosong ditolak validasi server.
     */
    public function testCreateRejectsMissingName(): void
    {
        $result = $this->postWithCsrf('holidays', [
            'holiday_date'  => '2026-05-02',
            'name'          => '',
            'type'          => 'national',
            'department_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/holidays/new');
        $result->assertSessionHas('errors');
    }

    /**
     * Memastikan departemen yang tidak ada ditolak service.
     */
    public function testCreateRejectsUnknownDepartment(): void
    {
        $result = $this->postWithCsrf('holidays', [
            'holiday_date'  => '2026-05-02',
            'name'          => 'Departemen Palsu',
            'type'          => 'company',
            'department_id' => '999',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/holidays/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('holidays')->where('name', 'Departemen Palsu')->countAllResults());
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan perubahan tanggal/lingkup meng-enqueue tanggal lama dan baru.
     */
    public function testUpdateEnqueuesOldAndNewDates(): void
    {
        $result = $this->postWithCsrf('holidays/1', [
            'holiday_date'  => '2027-12-31',
            'name'          => 'Natal Diperbarui',
            'type'          => 'national',
            'department_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/holidays');
        $result->assertSessionHas('success');

        $row = $this->db->table('holidays')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('2027-12-31', $row['holiday_date']);
        self::assertSame('Natal Diperbarui', $row['name']);

        self::assertSame([5, 6, 8, 10], $this->queuedEmployeeIds('2026-12-25'));
        self::assertSame([5, 6, 8, 10], $this->queuedEmployeeIds('2027-12-31'));
    }

    /**
     * Memastikan perubahan ke tanggal+lingkup yang sudah ada ditolak.
     */
    public function testUpdateRejectsDuplicateScope(): void
    {
        $result = $this->postWithCsrf('holidays/1', [
            'holiday_date'  => '2027-01-01',
            'name'          => 'Bentrok Tahun Baru',
            'type'          => 'national',
            'department_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/holidays/1/edit');
        $result->assertSessionHas('error');

        $row = $this->db->table('holidays')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('2026-12-25', $row['holiday_date']);
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan perubahan lingkup libur meng-enqueue pegawai pada lingkup
     * lama dan lingkup baru di tanggal yang sama, tanpa pegawai lain.
     */
    public function testUpdateDepartmentScopeEnqueuesOldAndNewDepartments(): void
    {
        $result = $this->postWithCsrf('holidays/2', [
            'holiday_date'  => '2026-12-25',
            'name'          => 'Cuti SDM Diperbarui',
            'type'          => 'company',
            'department_id' => '1',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/holidays');
        $result->assertSessionHas('success');

        $row = $this->db->table('holidays')->where('id', 2)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame(1, (int) $row['department_id']);

        self::assertSame([5, 6, 8, 10], $this->queuedEmployeeIds('2026-12-25'));
        self::assertSame(4, $this->db->table('calculation_queue')->countAllResults());
        self::assertSame([CalculationService::REASON_HOLIDAY], $this->queuedReasons());
    }

    /**
     * Memastikan penghapusan libur meng-enqueue tanggalnya.
     */
    public function testDeleteEnqueuesAffectedEmployees(): void
    {
        $result = $this->postWithCsrf('holidays/2/delete', [], $this->authSession('admin'));

        $result->assertRedirectTo('/holidays');
        $result->assertSessionHas('success');
        self::assertSame(0, $this->db->table('holidays')->where('id', 2)->countAllResults());
        self::assertSame([6], $this->queuedEmployeeIds('2026-12-25'));
    }

    /**
     * Memastikan halaman ubah hari libur yang tidak ada menghasilkan 404.
     */
    public function testEditingUnknownHolidayReturnsNotFound(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->getWithSession('holidays/999/edit', 'admin');
    }

    /**
     * Memastikan penghapusan hari libur yang tidak ada menghasilkan 404.
     */
    public function testDeletingUnknownHolidayReturnsNotFound(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->postWithCsrf('holidays/999/delete', [], $this->authSession('admin'));
    }

    /**
     * Mengambil ID pegawai pada antrian untuk satu tanggal, terurut menaik.
     *
     * @param string $date tanggal kerja format `Y-m-d`
     *
     * @return list<int> ID pegawai yang diantrikan
     */
    private function queuedEmployeeIds(string $date): array
    {
        $rows = $this->db->table('calculation_queue')
            ->select('employee_id')
            ->where('work_date', $date)
            ->orderBy('employee_id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['employee_id'], $rows);
    }

    /**
     * Mengambil alasan antrian yang tercatat, tanpa duplikat.
     *
     * @return list<string> alasan antrian
     */
    private function queuedReasons(): array
    {
        $rows = $this->db->table('calculation_queue')
            ->select('reason')
            ->distinct()
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): string => (string) $row['reason'], $rows);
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
                'id'                   => 1,
                'username'             => 'user',
                'name'                 => 'User Uji',
                'role'                 => $role,
                'department_id'        => null,
                'must_change_password' => false,
            ],
        ];
    }
}
