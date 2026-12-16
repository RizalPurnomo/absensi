<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Attendance\LateMode;
use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use CodeIgniter\Test\TestResponse;
use Config\Services;

/**
 * Menguji halaman Settings: hak akses, validasi, audit, dan efek ke kalkulasi
 * berikutnya (acceptance T-028).
 *
 * Fixture memakai delapan pengaturan bawaan pada docs/DATABASE.md. Perubahan
 * nilai diperiksa langsung di tabel `settings`, `audit_logs`, dan `Policy`
 * yang dibangun ulang dari database.
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6 dan docs/TASKS.md T-028.
 *
 * @internal
 */
final class SettingsControllerTest extends CIUnitTestCase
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
    private const NOW = '2026-12-13 00:00:00';

    /** ID pengguna pelaku pada sesi uji. */
    private const ACTOR_ID = 9;

    /**
     * Mengisi delapan pengaturan bawaan beserta deskripsinya.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Services::injectMock('cache', new MockCache());

        $settings = [
            ['late_mode', 'from_start', 'Mode hitung terlambat'],
            ['single_punch_as_absent', '0', 'Satu tap dianggap alpha'],
            ['alpha_grace_minutes', '120', 'Tenggang alpha'],
            ['punch_dedupe_minutes', '5', 'Jarak deduplikasi tap'],
            ['offday_overtime_min_min', '30', 'Minimum lembur hari libur'],
            ['offday_overtime_step_min', '30', 'Kelipatan lembur hari libur'],
            ['adms_auto_register', '1', 'Auto-register device'],
            ['employee_name_sync', '1', 'Sinkron nama pegawai ke mesin'],
            ['company_timezone', 'Asia/Jakarta', 'Zona waktu perusahaan'],
        ];

        foreach ($settings as [$key, $value, $description]) {
            $this->db->table('settings')->insert([
                'setting_key'   => $key,
                'setting_value' => $value,
                'description'   => $description,
                'updated_at'    => self::NOW,
            ]);
        }
    }

    /**
     * Memastikan hanya admin yang dapat membuka halaman pengaturan.
     */
    public function testOnlyAdminCanAccessSettings(): void
    {
        $this->get('settings')->assertRedirectTo('/login');

        $this->getWithSession('settings', 'hr')->assertStatus(403);
        $this->getWithSession('settings', 'supervisor')->assertStatus(403);
        $this->getWithSession('settings', 'admin')->assertStatus(200);
    }

    /**
     * Memastikan form menampilkan kunci dan nilai pengaturan saat ini.
     */
    public function testFormShowsCurrentSettings(): void
    {
        $result = $this->getWithSession('settings', 'admin');

        $result->assertStatus(200);
        $result->assertSee('Mode hitung terlambat');
        $result->assertSee('from_start');
        $result->assertSee('Asia/Jakarta');
        $result->assertSee('late_mode');
        $result->assertSee('Sinkron nama pegawai ke mesin');
    }

    /**
     * Memastikan perubahan tersimpan, tercatat audit, dan dipakai Policy berikutnya.
     */
    public function testUpdateSavesValuesWritesAuditAndAffectsNextPolicy(): void
    {
        $result = $this->postWithCsrf('settings', $this->payload([
            'late_mode'                => 'excess_only',
            'single_punch_as_absent'   => '1',
            'alpha_grace_minutes'      => '90',
            'punch_dedupe_minutes'     => '10',
            'offday_overtime_min_min'  => '45',
            'offday_overtime_step_min' => '15',
            'adms_auto_register'       => '0',
            'employee_name_sync'       => '0',
            'company_timezone'         => 'Asia/Makassar',
        ]), $this->authSession());

        $result->assertRedirectTo('/settings');
        $result->assertSessionHas('success');

        self::assertSame('excess_only', $this->settingValue('late_mode'));
        self::assertSame('1', $this->settingValue('single_punch_as_absent'));
        self::assertSame('90', $this->settingValue('alpha_grace_minutes'));
        self::assertSame('10', $this->settingValue('punch_dedupe_minutes'));
        self::assertSame('45', $this->settingValue('offday_overtime_min_min'));
        self::assertSame('15', $this->settingValue('offday_overtime_step_min'));
        self::assertSame('0', $this->settingValue('adms_auto_register'));
        self::assertSame('0', $this->settingValue('employee_name_sync'));
        self::assertSame('Asia/Makassar', $this->settingValue('company_timezone'));

        self::assertSame(9, $this->db->table('audit_logs')->countAllResults());

        $audit = $this->auditFor('late_mode');
        self::assertSame('settings', (string) $audit['entity']);
        self::assertSame(self::ACTOR_ID, (int) $audit['user_id']);
        self::assertSame('0.0.0.0', (string) $audit['ip_address']);

        $oldValues = $this->decode((string) $audit['old_values']);
        $newValues = $this->decode((string) $audit['new_values']);
        self::assertSame('from_start', (string) $oldValues['value']);
        self::assertSame('excess_only', (string) $newValues['value']);

        $policy = Services::policyFactory(false)->create();
        self::assertSame(LateMode::ExcessOnly, $policy->lateMode);
        self::assertTrue($policy->singlePunchAsAbsent);
        self::assertSame(90, $policy->alphaGraceMinutes);
        self::assertSame(10, $policy->punchDedupeMinutes);
        self::assertSame(45, $policy->offDayOvertimeMinMinutes);
        self::assertSame(15, $policy->offDayOvertimeStepMinutes);
    }

    /**
     * Memastikan nilai tidak sah ditolak tanpa mengubah database atau audit.
     */
    public function testInvalidValuesAreRejectedWithoutWriting(): void
    {
        $result = $this->postWithCsrf('settings', $this->payload([
            'late_mode'           => 'lainnya',
            'single_punch_as_absent' => '2',
            'alpha_grace_minutes' => '-1',
            'punch_dedupe_minutes' => 'abc',
            'company_timezone'    => 'Mars/Olympus',
        ]), $this->authSession());

        $result->assertRedirectTo('/settings');
        $result->assertSessionHas('errors');

        self::assertSame('from_start', $this->settingValue('late_mode'));
        self::assertSame('0', $this->settingValue('single_punch_as_absent'));
        self::assertSame('120', $this->settingValue('alpha_grace_minutes'));
        self::assertSame('5', $this->settingValue('punch_dedupe_minutes'));
        self::assertSame('Asia/Jakarta', $this->settingValue('company_timezone'));
        self::assertSame(0, $this->db->table('audit_logs')->countAllResults());
    }

    /**
     * Memastikan menyimpan nilai yang sama tidak menulis baris audit.
     */
    public function testUnchangedValuesWriteNoAudit(): void
    {
        $result = $this->postWithCsrf('settings', $this->payload(), $this->authSession());

        $result->assertRedirectTo('/settings');
        $result->assertSessionHas('success');
        self::assertSame(0, $this->db->table('audit_logs')->countAllResults());
    }

    /**
     * Mengambil nilai satu pengaturan dari database.
     *
     * @param string $key nama pengaturan
     *
     * @return string nilai tersimpan
     */
    private function settingValue(string $key): string
    {
        $row = $this->db->table('settings')
            ->select('setting_value')
            ->where('setting_key', $key)
            ->get(1)
            ->getRowArray();

        self::assertIsArray($row, 'Pengaturan ' . $key . ' tidak ditemukan.');

        return (string) $row['setting_value'];
    }

    /**
     * Mengambil baris audit `settings_update` terbaru untuk satu kunci.
     *
     * @param string $key nama pengaturan
     *
     * @return array<string, mixed> baris `audit_logs`
     */
    private function auditFor(string $key): array
    {
        $row = $this->db->table('audit_logs')
            ->where('action', 'settings_update')
            ->where('entity_id', $key)
            ->orderBy('id', 'DESC')
            ->get(1)
            ->getRowArray();

        self::assertIsArray($row, 'Audit settings_update untuk ' . $key . ' tidak ditemukan.');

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
     * Menyusun data form pengaturan dengan nilai bawaan yang sah.
     *
     * @param array<string, string> $overrides nilai yang diganti
     *
     * @return array<string, string> data form lengkap
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'late_mode'                => 'from_start',
            'single_punch_as_absent'   => '0',
            'alpha_grace_minutes'      => '120',
            'punch_dedupe_minutes'     => '5',
            'offday_overtime_min_min'  => '30',
            'offday_overtime_step_min' => '30',
            'adms_auto_register'       => '1',
            'employee_name_sync'       => '1',
            'company_timezone'         => 'Asia/Jakarta',
        ], $overrides);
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
     * Membuat isi sesi admin yang sudah login.
     *
     * @return array<string, mixed> data sesi pengguna
     */
    private function authSession(string $role = 'admin'): array
    {
        return [
            AuthService::SESSION_KEY => [
                'id'                   => self::ACTOR_ID,
                'username'             => 'admin',
                'name'                 => 'Administrator Uji',
                'role'                 => $role,
                'department_id'        => null,
                'must_change_password' => false,
            ],
        ];
    }
}
