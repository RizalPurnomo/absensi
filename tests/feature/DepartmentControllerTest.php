<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use CodeIgniter\Test\TestResponse;
use Config\Services;

/**
 * Menguji CRUD departemen dan validasi hierarki (acceptance T-009).
 *
 * @internal
 */
final class DepartmentControllerTest extends CIUnitTestCase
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
     * Menyiapkan hierarki departemen, pegawai, dan cache untuk seluruh tes.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Services::injectMock('cache', new MockCache());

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
                'parent_id'  => 1,
                'code'       => 'OPS-SUB',
                'name'       => 'Sub Operasional',
                'created_at' => self::NOW,
            ],
            [
                'id'         => 3,
                'parent_id'  => null,
                'code'       => 'HRD',
                'name'       => 'SDM',
                'created_at' => self::NOW,
            ],
            [
                'id'         => 4,
                'parent_id'  => null,
                'code'       => 'PARENT',
                'name'       => 'Induk Kosong',
                'created_at' => self::NOW,
            ],
            [
                'id'         => 5,
                'parent_id'  => 4,
                'code'       => 'CHILD',
                'name'       => 'Anak Kosong',
                'created_at' => self::NOW,
            ],
            [
                'id'         => 6,
                'parent_id'  => null,
                'code'       => 'EMPTY',
                'name'       => 'Departemen Kosong',
                'created_at' => self::NOW,
            ],
        ]);

        $this->db->table('employees')->insert([
            'id'            => 5,
            'employee_no'   => 'E005',
            'pin'           => '1001',
            'name'          => 'Pegawai Lima',
            'department_id' => 1,
            'status'        => 'active',
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Memastikan tamu diarahkan ke halaman login.
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('departments')->assertRedirectTo('/login');
    }

    /**
     * Memastikan hanya admin dan HR yang boleh mengakses master departemen.
     */
    public function testOnlyAdminAndHrCanAccess(): void
    {
        $this->getWithSession('departments', 'supervisor')->assertStatus(403);
        $this->getWithSession('departments', 'admin')->assertStatus(200);
        $this->getWithSession('departments', 'hr')->assertStatus(200);
    }

    /**
     * Memastikan daftar menampilkan departemen dan pencarian bekerja.
     */
    public function testIndexShowsDepartmentsAndSupportsSearch(): void
    {
        $result = $this->getWithSession('departments', 'admin');

        $result->assertStatus(200);
        $result->assertSee('Daftar departemen');
        $result->assertSee('Operasional');
        $result->assertSee('SDM');
        $result->assertSee('6 departemen ditemukan');

        $filtered = $this->getWithSession('departments?q=OPS', 'admin');

        $filtered->assertStatus(200);
        $filtered->assertSee('Operasional');
        $filtered->assertSee('Sub Operasional');
        $filtered->assertDontSee('Departemen Kosong');
    }

    /**
     * Memastikan departemen baru tersimpan beserta induk dan kepala.
     */
    public function testCreateSavesDepartmentWithParentAndHead(): void
    {
        $result = $this->postWithCsrf('departments', [
            'code'             => 'IT',
            'name'             => 'Teknologi Informasi',
            'parent_id'        => '1',
            'head_employee_id' => '5',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/departments');
        $result->assertSessionHas('success');

        $row = $this->db->table('departments')->where('code', 'IT')->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame(1, (int) $row['parent_id']);
        self::assertSame(5, (int) $row['head_employee_id']);
        self::assertSame('Teknologi Informasi', $row['name']);
    }

    /**
     * Memastikan kode departemen tetap unik.
     */
    public function testCreateRejectsDuplicateCode(): void
    {
        $before = $this->db->table('departments')->countAllResults();

        $result = $this->postWithCsrf('departments', [
            'code'             => 'OPS',
            'name'             => 'Operasional Baru',
            'parent_id'        => '',
            'head_employee_id' => '',
        ], $this->authSession('hr'));

        $result->assertRedirectTo('/departments/new');
        $result->assertSessionHas('error');
        self::assertSame($before, $this->db->table('departments')->countAllResults());
    }

    /**
     * Memastikan perubahan departemen tersimpan.
     */
    public function testUpdateSavesChanges(): void
    {
        $result = $this->postWithCsrf('departments/3', [
            'code'             => 'HRD2',
            'name'             => 'Sumber Daya Manusia',
            'parent_id'        => '1',
            'head_employee_id' => '5',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/departments');
        $result->assertSessionHas('success');

        $row = $this->db->table('departments')->where('id', 3)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('HRD2', $row['code']);
        self::assertSame('Sumber Daya Manusia', $row['name']);
        self::assertSame(1, (int) $row['parent_id']);
    }

    /**
     * Memastikan induk yang merupakan turunan sendiri ditolak.
     */
    public function testUpdateRejectsParentCycle(): void
    {
        $result = $this->postWithCsrf('departments/1', [
            'code'             => 'OPS',
            'name'             => 'Operasional',
            'parent_id'        => '2',
            'head_employee_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/departments/1/edit');
        $result->assertSessionHas('error');

        $row = $this->db->table('departments')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertNull($row['parent_id']);
    }

    /**
     * Memastikan departemen tidak dapat menjadi induk dirinya sendiri.
     */
    public function testUpdateRejectsSelfAsParent(): void
    {
        $result = $this->postWithCsrf('departments/1', [
            'code'             => 'OPS',
            'name'             => 'Operasional',
            'parent_id'        => '1',
            'head_employee_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/departments/1/edit');
        $result->assertSessionHas('error');

        $row = $this->db->table('departments')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertNull($row['parent_id']);
    }

    /**
     * Memastikan induk yang tidak ada ditolak.
     */
    public function testCreateRejectsUnknownParent(): void
    {
        $result = $this->postWithCsrf('departments', [
            'code'             => 'NEW',
            'name'             => 'Departemen Baru',
            'parent_id'        => '999',
            'head_employee_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/departments/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('departments')->where('code', 'NEW')->countAllResults());
    }

    /**
     * Memastikan kepala departemen yang tidak ada ditolak.
     */
    public function testCreateRejectsUnknownHeadEmployee(): void
    {
        $result = $this->postWithCsrf('departments', [
            'code'             => 'NEW',
            'name'             => 'Departemen Baru',
            'parent_id'        => '',
            'head_employee_id' => '999',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/departments/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('departments')->where('code', 'NEW')->countAllResults());
    }

    /**
     * Memastikan input tanpa kode ditolak validasi server.
     */
    public function testCreateRejectsMissingCode(): void
    {
        $result = $this->postWithCsrf('departments', [
            'code'             => '',
            'name'             => 'Tanpa Kode',
            'parent_id'        => '',
            'head_employee_id' => '',
        ], $this->authSession('admin'));

        $result->assertRedirectTo('/departments/new');
        $result->assertSessionHas('errors');
        self::assertSame(0, $this->db->table('departments')->where('name', 'Tanpa Kode')->countAllResults());
    }

    /**
     * Memastikan departemen yang masih punya pegawai tidak dapat dihapus.
     */
    public function testDeleteRejectsDepartmentWithEmployees(): void
    {
        $result = $this->postWithCsrf('departments/1/delete', [], $this->authSession('admin'));

        $result->assertRedirectTo('/departments');
        $result->assertSessionHas('error');
        self::assertSame(1, $this->db->table('departments')->where('id', 1)->countAllResults());
    }

    /**
     * Memastikan departemen yang masih punya sub-departemen tidak dapat dihapus.
     */
    public function testDeleteRejectsDepartmentWithChildren(): void
    {
        $result = $this->postWithCsrf('departments/4/delete', [], $this->authSession('hr'));

        $result->assertRedirectTo('/departments');
        $result->assertSessionHas('error');
        self::assertSame(1, $this->db->table('departments')->where('id', 4)->countAllResults());
    }

    /**
     * Memastikan departemen tanpa relasi dapat dihapus.
     */
    public function testDeleteRemovesUnusedDepartment(): void
    {
        $result = $this->postWithCsrf('departments/6/delete', [], $this->authSession('admin'));

        $result->assertRedirectTo('/departments');
        $result->assertSessionHas('success');
        self::assertSame(0, $this->db->table('departments')->where('id', 6)->countAllResults());
    }

    /**
     * Memastikan departemen yang tidak ada menghasilkan halaman tidak ditemukan.
     */
    public function testEditingUnknownDepartmentReturnsNotFound(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->getWithSession('departments/999/edit', 'admin');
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
