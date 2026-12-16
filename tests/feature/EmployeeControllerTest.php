<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;

/**
 * Menguji master pegawai, perubahan status, dan impor CSV (acceptance T-010).
 *
 * Impor CSV diuji pada dua tingkat: melalui controller dengan berkas unggahan
 * palsu pada `$_FILES`, dan langsung ke service untuk memastikan pemetaan
 * header, pemisah kolom, serta laporan baris yang dilewati.
 *
 * @internal
 */
final class EmployeeControllerTest extends CIUnitTestCase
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

    /** Path berkas CSV sementara yang harus dihapus setelah tes. */
    private ?string $tempCsvPath = null;

    /**
     * Menyiapkan departemen dan pegawai uji.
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
                'id'            => 10,
                'employee_no'   => 'E010',
                'pin'           => '2001',
                'nik'           => '3171010101010001',
                'name'          => 'Andi Pratama',
                'department_id' => 1,
                'position'      => 'Staff',
                'join_date'     => '2025-01-02',
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 11,
                'employee_no'   => 'E011',
                'pin'           => '2002',
                'nik'           => null,
                'name'          => 'Budi Santoso',
                'department_id' => 2,
                'position'      => 'Supervisor',
                'join_date'     => '2024-06-01',
                'status'        => 'inactive',
                'created_at'    => self::NOW,
            ],
        ]);
    }

    /**
     * Membersihkan berkas sementara dan superglobal unggahan.
     */
    protected function tearDown(): void
    {
        if ($this->tempCsvPath !== null && is_file($this->tempCsvPath)) {
            unlink($this->tempCsvPath);
        }

        $this->tempCsvPath = null;
        Services::superglobals()->setFilesArray([]);

        parent::tearDown();
    }

    /**
     * Memastikan tamu diarahkan ke halaman login.
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('employees')->assertRedirectTo('/login');
    }

    /**
     * Memastikan hanya admin dan HR yang boleh mengakses master pegawai.
     */
    public function testOnlyAdminAndHrCanAccess(): void
    {
        $this->getWithSession('employees', 'supervisor')->assertStatus(403);
        $this->getWithSession('employees', 'admin')->assertStatus(200);
        $this->getWithSession('employees', 'hr')->assertStatus(200);
    }

    /**
     * Memastikan daftar pegawai tampil dan pencarian serta filter bekerja.
     */
    public function testIndexShowsEmployeesWithSearchAndFilters(): void
    {
        $result = $this->getWithSession('employees', 'admin');

        $result->assertStatus(200);
        $result->assertSee('Daftar pegawai');
        $result->assertSee('Andi Pratama');
        $result->assertSee('Budi Santoso');
        $result->assertSee('2 pegawai ditemukan');

        $searched = $this->getWithSession('employees?q=Andi', 'admin');
        $searched->assertStatus(200);
        $searched->assertSee('Andi Pratama');
        $searched->assertDontSee('Budi Santoso');

        $inactive = $this->getWithSession('employees?status=inactive', 'admin');
        $inactive->assertStatus(200);
        $inactive->assertSee('Budi Santoso');
        $inactive->assertDontSee('Andi Pratama');

        $byDepartment = $this->getWithSession('employees?department_id=1', 'hr');
        $byDepartment->assertStatus(200);
        $byDepartment->assertSee('Andi Pratama');
        $byDepartment->assertDontSee('Budi Santoso');
    }

    /**
     * Memastikan pegawai baru tersimpan dengan status aktif.
     */
    public function testCreateSavesEmployeeAsActive(): void
    {
        $result = $this->postWithCsrf('employees', [
            'employee_no'   => 'E020',
            'pin'           => '3001',
            'nik'           => '3171010101010020',
            'name'          => 'Citra Lestari',
            'department_id' => '1',
            'position'      => 'Analis',
            'join_date'     => '2025-02-01',
            'resign_date'   => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/employees');
        $result->assertSessionHas('success');

        $row = $this->db->table('employees')->where('employee_no', 'E020')->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('3001', $row['pin']);
        self::assertSame('Citra Lestari', $row['name']);
        self::assertSame(1, (int) $row['department_id']);
        self::assertSame('active', $row['status']);
        self::assertSame('2025-02-01', $row['join_date']);
    }

    /**
     * Memastikan nomor pegawai tetap unik.
     */
    public function testCreateRejectsDuplicateEmployeeNo(): void
    {
        $before = $this->db->table('employees')->countAllResults();

        $result = $this->postWithCsrf('employees', $this->validForm([
            'employee_no' => 'E010',
            'pin'         => '3001',
        ]), $this->authSession('hr'));

        $result->assertRedirectTo('/employees/new');
        $result->assertSessionHas('error');
        self::assertSame($before, $this->db->table('employees')->countAllResults());
    }

    /**
     * Memastikan PIN tetap unik.
     */
    public function testCreateRejectsDuplicatePin(): void
    {
        $result = $this->postWithCsrf('employees', $this->validForm([
            'employee_no' => 'E020',
            'pin'         => '2001',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/employees/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('employees')->where('employee_no', 'E020')->countAllResults());
    }

    /**
     * Memastikan departemen yang tidak ada ditolak service.
     */
    public function testCreateRejectsUnknownDepartment(): void
    {
        $result = $this->postWithCsrf('employees', $this->validForm([
            'employee_no'   => 'E020',
            'pin'           => '3001',
            'department_id' => '999',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/employees/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('employees')->where('employee_no', 'E020')->countAllResults());
    }

    /**
     * Memastikan tanggal tidak valid ditolak validasi server.
     */
    public function testCreateRejectsInvalidDate(): void
    {
        $result = $this->postWithCsrf('employees', $this->validForm([
            'employee_no' => 'E020',
            'pin'         => '3001',
            'join_date'   => '2026-02-31',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/employees/new');
        $result->assertSessionHas('errors');
        self::assertSame(0, $this->db->table('employees')->where('employee_no', 'E020')->countAllResults());
    }

    /**
     * Memastikan PIN dengan karakter di luar pola ditolak validasi server.
     */
    public function testCreateRejectsInvalidPinPattern(): void
    {
        $result = $this->postWithCsrf('employees', $this->validForm([
            'employee_no' => 'E020',
            'pin'         => '30 01',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/employees/new');
        $result->assertSessionHas('errors');
        self::assertSame(0, $this->db->table('employees')->where('employee_no', 'E020')->countAllResults());
    }

    /**
     * Memastikan perubahan pegawai tersimpan dan nomor/PIN sendiri tidak
     * dianggap duplikat.
     */
    public function testUpdateSavesChanges(): void
    {
        $result = $this->postWithCsrf('employees/10', [
            'employee_no'   => 'E010',
            'pin'           => '2001',
            'nik'           => '3171010101010001',
            'name'          => 'Andi Pratama Putra',
            'department_id' => '2',
            'position'      => 'Koordinator',
            'join_date'     => '2025-01-02',
            'resign_date'   => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/employees');
        $result->assertSessionHas('success');

        $row = $this->db->table('employees')->where('id', 10)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('Andi Pratama Putra', $row['name']);
        self::assertSame(2, (int) $row['department_id']);
        self::assertSame('Koordinator', $row['position']);
        self::assertSame('active', $row['status']);
    }

    /**
     * Memastikan mengubah pegawai yang tidak ada menghasilkan 404.
     */
    public function testEditingUnknownEmployeeReturnsNotFound(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->getWithSession('employees/999/edit', 'admin');
    }

    /**
     * Memastikan menyimpan perubahan pegawai yang tidak ada menghasilkan 404.
     */
    public function testUpdatingUnknownEmployeeReturnsNotFound(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->postWithCsrf('employees/999', $this->validForm([
            'employee_no' => 'E999',
            'pin'         => '9999',
        ]), $this->authSession('admin'));
    }

    /**
     * Memastikan pegawai dinonaktifkan tanpa dihapus, lalu dapat diaktifkan.
     */
    public function testDeactivateAndActivateKeepTheRow(): void
    {
        $before = $this->db->table('employees')->countAllResults();

        $deactivated = $this->postWithCsrf('employees/10/deactivate', [], $this->authSession('admin'));
        $deactivated->assertRedirectTo('/employees');
        $deactivated->assertSessionHas('success');

        $row = $this->db->table('employees')->where('id', 10)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('inactive', $row['status']);

        $activated = $this->postWithCsrf('employees/11/activate', [], $this->authSession('hr'));
        $activated->assertRedirectTo('/employees');
        $activated->assertSessionHas('success');

        $row = $this->db->table('employees')->where('id', 11)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('active', $row['status']);
        self::assertSame($before, $this->db->table('employees')->countAllResults());
    }

    /**
     * Memastikan halaman impor menampilkan format kolom.
     */
    public function testImportFormShowsColumnFormat(): void
    {
        $result = $this->getWithSession('employees/import', 'hr');

        $result->assertStatus(200);
        $result->assertSee('Unggah berkas CSV');
        $result->assertSee('employee_no,pin,nik,name,department_code,position,join_date');
    }

    /**
     * Memastikan unggahan tanpa berkas dilaporkan sebagai kesalahan.
     */
    public function testImportWithoutFileShowsError(): void
    {
        $result = $this->postWithCsrf('employees/import', [], $this->authSession('admin'));

        $result->assertRedirectTo('/employees/import');
        $result->assertSessionHas('error');
    }

    /**
     * Memastikan berkas non-CSV ditolak sebelum diproses.
     */
    public function testImportRejectsNonCsvFile(): void
    {
        $this->attachCsv('employee_no,pin,name,department_code' . "\n" . 'E020,3001,Citra,OPS', 'employees.txt');

        $result = $this->postWithCsrf('employees/import', [], $this->authSession('admin'));

        $result->assertRedirectTo('/employees/import');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('employees')->where('employee_no', 'E020')->countAllResults());
    }

    /**
     * Memastikan baris valid tetap disimpan dan baris bermasalah dilaporkan
     * per baris tanpa menggagalkan seluruh impor.
     */
    public function testImportKeepsValidRowsAndReportsInvalidRows(): void
    {
        $csv = implode("\n", [
            'employee_no,pin,nik,name,department_code,position,join_date',
            'E020,3001,,Citra Lestari,OPS,Analis,2025-02-01',
            'E021,3002,,Dedi Kurniawan,NONE,Staff,2025-02-01',
            'E010,3003,,Duplikat Nomor,OPS,Staff,2025-02-01',
            'E023,3004,,Eka Saputra,OPS,Staff,2025-02-31',
        ]);

        $this->attachCsv($csv, 'employees.csv');

        $result = $this->postWithCsrf('employees/import', [], $this->authSession('admin'));

        $result->assertRedirectTo('/employees/import');
        $result->assertSessionHas('success');

        self::assertSame(1, $this->db->table('employees')->where('employee_no', 'E020')->countAllResults());

        $errors = session()->getFlashdata('import_errors');
        self::assertIsArray($errors);
        self::assertCount(3, $errors);
        self::assertSame(3, $errors[0]['line']);
        self::assertSame('E021', $errors[0]['identifier']);
        self::assertSame(4, $errors[1]['line']);
        self::assertSame('E010', $errors[1]['identifier']);
        self::assertSame(5, $errors[2]['line']);
        self::assertSame('E023', $errors[2]['identifier']);
    }

    /**
     * Memastikan impor tanpa header dan dengan pemisah titik koma didukung.
     */
    public function testServiceImportSupportsHeaderlessSemicolonFile(): void
    {
        $csv = implode("\n", [
            'E030;3003;;Eka Saputra;OPS;Staff;2025-03-01',
            'E031;3004;;Fajar Nugroho;OPS;Staff;bukan-tanggal',
        ]);

        $result = Services::employeeService()->import($csv, new \DateTimeImmutable(self::NOW));

        self::assertSame(1, $result->imported);
        self::assertSame(1, $result->skipped);
        self::assertSame(2, $result->errors[0]['line']);
        self::assertSame('E031', $result->errors[0]['identifier']);
        self::assertSame(1, $this->db->table('employees')->where('employee_no', 'E030')->countAllResults());
        self::assertSame(0, $this->db->table('employees')->where('employee_no', 'E031')->countAllResults());
    }

    /**
     * Memastikan pegawai dengan data opsional kosong tetap dapat disimpan.
     */
    public function testCreateAllowsEmptyOptionalFields(): void
    {
        $result = $this->postWithCsrf('employees', [
            'employee_no'   => 'E040',
            'pin'           => '4001',
            'nik'           => '',
            'name'          => 'Tanpa NIK',
            'department_id' => '1',
            'position'      => '',
            'join_date'     => '',
            'resign_date'   => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/employees');
        $result->assertSessionHas('success');

        $row = $this->db->table('employees')->where('employee_no', 'E040')->get()->getRowArray();
        self::assertIsArray($row);
        self::assertNull($row['nik']);
        self::assertNull($row['position']);
        self::assertNull($row['join_date']);
    }

    /**
     * Memastikan form pegawai menyediakan field nama mesin.
     */
    public function testFormShowsDeviceNameField(): void
    {
        $result = $this->getWithSession('employees/new', 'admin');

        $result->assertStatus(200);
        $result->assertSee('Nama di mesin');
        $result->assertSee('name="device_name"');
    }

    /**
     * Memastikan nama mesin ikut tersimpan saat pegawai dibuat.
     */
    public function testCreateStoresDeviceName(): void
    {
        $result = $this->postWithCsrf('employees', $this->validForm([
            'device_name' => 'Andi Mesin',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/employees');
        $result->assertSessionHas('success');

        $row = $this->db->table('employees')->where('employee_no', 'E020')->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('Andi Mesin', (string) $row['device_name']);
    }

    /**
     * Memastikan perubahan nama menghasilkan satu perintah per device aktif bermodel PIN sama.
     */
    public function testNameChangeQueuesOneCommandPerActiveDeviceWithPin(): void
    {
        $this->insertDevice(1, 'active');
        $this->insertDevice(2, 'active');
        $this->insertDevice(3, 'disabled');
        $this->insertDevice(4, 'active');
        $this->insertDeviceUser(1, 1, '2001', 10);
        $this->insertDeviceUser(2, 2, '2001', 10);
        $this->insertDeviceUser(3, 3, '2001', 10);
        $this->insertDeviceUser(4, 4, '2002', 11);

        $result = $this->postWithCsrf('employees/10', $this->validForm([
            'employee_no' => 'E010',
            'pin'         => '2001',
            'name'        => 'Andi Pratama Baru',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/employees');
        $result->assertSessionHas('success');

        $commands = $this->db->table('device_commands')
            ->select('device_id, command_text')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        self::assertCount(2, $commands);
        self::assertSame([1, 2], array_map(static fn (array $row): int => (int) $row['device_id'], $commands));

        foreach ($commands as $command) {
            self::assertStringContainsString('DATA UPDATE USERINFO PIN=2001', (string) $command['command_text']);
            self::assertStringContainsString("Name=Andi Pratama Baru", (string) $command['command_text']);
        }

        $statuses = $this->db->table('device_users')
            ->select('device_id, push_status, last_command_id')
            ->orderBy('device_id', 'ASC')
            ->get()
            ->getResultArray();

        self::assertSame(['queued', 'queued', 'none', 'none'], array_map(
            static fn (array $row): string => (string) $row['push_status'],
            $statuses,
        ));
        self::assertNotNull($statuses[0]['last_command_id']);
        self::assertNotNull($statuses[1]['last_command_id']);
    }

    /**
     * Memastikan perubahan nama mesin memakai nilai field, bukan nama lengkap.
     */
    public function testDeviceNameChangeQueuesCommandWithDeviceName(): void
    {
        $this->insertDevice(1, 'active');
        $this->insertDeviceUser(1, 1, '2001', 10);

        $this->postWithCsrf('employees/10', $this->validForm([
            'employee_no' => 'E010',
            'pin'         => '2001',
            'name'        => 'Andi Pratama',
            'device_name' => 'Andi Mesin',
        ]), $this->authSession('admin'))->assertRedirectTo('/employees');

        $command = $this->db->table('device_commands')->get()->getRowArray();
        self::assertIsArray($command);
        self::assertStringContainsString("Name=Andi Mesin", (string) $command['command_text']);
        self::assertStringNotContainsString('Name=Andi Pratama', (string) $command['command_text']);
    }

    /**
     * Memastikan sinkronisasi otomatis dapat dimatikan lewat pengaturan.
     */
    public function testAutoNameSyncCanBeDisabled(): void
    {
        $this->db->table('settings')->insert([
            'setting_key'   => 'employee_name_sync',
            'setting_value' => '0',
            'updated_at'    => self::NOW,
        ]);
        $this->insertDevice(1, 'active');
        $this->insertDeviceUser(1, 1, '2001', 10);

        $this->postWithCsrf('employees/10', $this->validForm([
            'employee_no' => 'E010',
            'pin'         => '2001',
            'name'        => 'Andi Pratama Baru',
        ]), $this->authSession('admin'))->assertRedirectTo('/employees');

        self::assertSame(0, $this->db->table('device_commands')->countAllResults());
    }

    /**
     * Memastikan nama lengkap yang berubah tidak dikirim bila nama mesin ditetapkan.
     */
    public function testFullNameChangeDoesNotOverrideExplicitDeviceName(): void
    {
        $this->db->table('employees')->where('id', 10)->update(['device_name' => 'Andi Mesin']);
        $this->insertDevice(1, 'active');
        $this->insertDeviceUser(1, 1, '2001', 10);

        $this->postWithCsrf('employees/10', $this->validForm([
            'employee_no' => 'E010',
            'pin'         => '2001',
            'name'        => 'Andi Pratama Baru',
            'device_name' => 'Andi Mesin',
        ]), $this->authSession('admin'))->assertRedirectTo('/employees');

        self::assertSame(0, $this->db->table('device_commands')->countAllResults());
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

    /**
     * Menyisipkan device uji.
     *
     * @param int    $id     ID device
     * @param string $status status device
     */
    private function insertDevice(int $id, string $status): void
    {
        $this->db->table('devices')->insert([
            'id'            => $id,
            'serial_number' => 'TEST' . $id,
            'name'          => 'Mesin ' . $id,
            'timezone'      => 'Asia/Jakarta',
            'status'        => $status,
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Menyisipkan pengguna mesin yang sudah terhubung ke pegawai.
     *
     * @param int    $id         ID baris device_users
     * @param int    $deviceId   ID device
     * @param string $pin        PIN mesin
     * @param int    $employeeId ID pegawai
     */
    private function insertDeviceUser(int $id, int $deviceId, string $pin, int $employeeId): void
    {
        $this->db->table('device_users')->insert([
            'id'            => $id,
            'device_id'     => $deviceId,
            'pin'           => $pin,
            'name'          => 'Nama lama',
            'privilege'     => 0,
            'employee_id'   => $employeeId,
            'push_status'   => 'none',
            'first_seen_at' => self::NOW,
            'last_seen_at'  => self::NOW,
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Menyusun data form pegawai yang valid dengan penimpaan nilai tertentu.
     *
     * @param array<string, mixed> $overrides nilai yang diganti
     *
     * @return array<string, mixed> data form
     */
    private function validForm(array $overrides = []): array
    {
        return array_merge([
            'employee_no'   => 'E020',
            'pin'           => '3001',
            'nik'           => '',
            'name'          => 'Pegawai Baru',
            'department_id' => '1',
            'position'      => 'Staff',
            'join_date'     => '2025-02-01',
            'resign_date'   => '',
        ], $overrides);
    }

    /**
     * Menempelkan berkas CSV sementara pada superglobal unggahan.
     *
     * `FeatureTestTrait` tidak menyediakan API unggah berkas, sehingga
     * `$_FILES` diisi langsung. Berkas tetap berada di direktori sementara
     * sistem dan dihapus pada `tearDown()`.
     *
     * @param string $content      isi berkas CSV
     * @param string $originalName nama berkas yang dikirim klien
     */
    private function attachCsv(string $content, string $originalName): void
    {
        $path = tempnam(sys_get_temp_dir(), 'employee_csv_');

        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->tempCsvPath = $path;

        Services::superglobals()->setFilesArray([
            'csv_file' => [
                'name'     => $originalName,
                'type'     => 'text/csv',
                'tmp_name' => $path,
                'error'    => UPLOAD_ERR_OK,
                'size'     => filesize($path),
            ],
        ]);
    }
}
