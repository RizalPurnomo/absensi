<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\InitialSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * Memverifikasi seeder awal mengisi exception_types, settings, dan admin
 * (acceptance criteria T-002).
 *
 * @internal
 */
final class InitialSeederTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support
     * sehingga tanpa ini migration aplikasi tidak ikut dijalankan.
     *
     * @var string
     */
    protected $namespace = 'App';

    private const ADMIN_USERNAME = 'admin_seed_test';
    private const ADMIN_PASSWORD = 'rahasia-seed-test';

    /**
     * Mengembalikan variabel environment yang dipakai tes agar tidak bocor.
     */
    protected function tearDown(): void
    {
        unset($_ENV['ADMIN_USERNAME'], $_ENV['ADMIN_PASSWORD']);

        parent::tearDown();
    }

    /**
     * Memastikan jenis izin/cuti dan settings terisi sesuai docs/DATABASE.md.
     */
    public function testSeederFillsExceptionTypesAndSettings(): void
    {
        $this->configureAdminCredentials();
        $this->seed(InitialSeeder::class);

        self::assertSame(4, $this->db->table('exception_types')->countAllResults());
        self::assertSame(9, $this->db->table('settings')->countAllResults());

        $sakit = $this->fetchRow('exception_types', 'code', 'SAKIT');
        self::assertSame(0, (int) $sakit['counts_as_present']);
        self::assertSame(1, (int) $sakit['is_paid']);
        self::assertSame(1, (int) $sakit['requires_attachment']);

        $dinas = $this->fetchRow('exception_types', 'code', 'DINAS');
        self::assertSame(1, (int) $dinas['counts_as_present']);

        self::assertSame('from_start', $this->fetchRow('settings', 'setting_key', 'late_mode')['setting_value']);
        self::assertSame('1', $this->fetchRow('settings', 'setting_key', 'employee_name_sync')['setting_value']);
        self::assertSame(
            'Asia/Jakarta',
            $this->fetchRow('settings', 'setting_key', 'company_timezone')['setting_value'],
        );
    }

    /**
     * Memastikan akun admin dibuat dari environment dengan password ter-hash.
     */
    public function testSeederCreatesAdminFromEnvironment(): void
    {
        $this->configureAdminCredentials();
        $this->seed(InitialSeeder::class);

        $admin = $this->fetchRow('users', 'username', self::ADMIN_USERNAME);

        self::assertSame('admin', $admin['role']);
        self::assertSame(1, (int) $admin['is_active']);
        self::assertSame(1, (int) $admin['must_change_password']);
        self::assertNotSame(self::ADMIN_PASSWORD, $admin['password_hash']);
        self::assertTrue(password_verify(self::ADMIN_PASSWORD, (string) $admin['password_hash']));
    }

    /**
     * Memastikan seeder idempoten: dijalankan dua kali tidak menggandakan data.
     */
    public function testSeederIsIdempotent(): void
    {
        $this->configureAdminCredentials();
        $this->seed(InitialSeeder::class);
        $this->seed(InitialSeeder::class);

        self::assertSame(4, $this->db->table('exception_types')->countAllResults());
        self::assertSame(9, $this->db->table('settings')->countAllResults());
        self::assertSame(
            1,
            $this->db->table('users')->where('username', self::ADMIN_USERNAME)->countAllResults(),
        );
    }

    /**
     * Mengisi kredensial admin uji ke environment sebelum seeder dijalankan.
     */
    private function configureAdminCredentials(): void
    {
        $_ENV['ADMIN_USERNAME'] = self::ADMIN_USERNAME;
        $_ENV['ADMIN_PASSWORD'] = self::ADMIN_PASSWORD;
    }

    /**
     * Mengambil satu baris berdasarkan kolom dan nilainya.
     *
     * @param string $table  nama tabel
     * @param string $column nama kolom kunci
     * @param string $value  nilai yang dicari
     *
     * @return array<string, mixed>
     */
    private function fetchRow(string $table, string $column, string $value): array
    {
        $row = $this->db->table($table)->where($column, $value)->get()->getRowArray();

        self::assertIsArray($row, "Baris {$table}.{$column}={$value} tidak ditemukan.");

        return $row;
    }
}
