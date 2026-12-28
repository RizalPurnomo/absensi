<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Spreadsheet\SimpleXlsx;
use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use DateTimeImmutable;

/**
 * Menguji grid jadwal bulanan, penugasan manual/massal, idempotensi upsert,
 * antrian hitung ulang, dan pembatasan akses supervisor (T-014).
 *
 * Fixture sengaja mencakup jadwal manual, jadwal hasil pola, sel OFF eksplisit,
 * pegawai nonaktif, dan dua departemen agar aturan sumber jadwal serta
 * pembatasan departemen teruji.
 *
 * @internal
 */
final class ScheduleControllerTest extends CIUnitTestCase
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

    /** @var list<string> Path berkas unggahan sementara yang dihapus pada tearDown. */
    private array $tempUploadPaths = [];

    /**
     * Menyiapkan departemen, shift, pegawai, dan jadwal awal.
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

        $this->db->table('shifts')->insertBatch([
            [
                'id'                 => 1,
                'code'               => 'PAGI',
                'name'               => 'Shift Pagi',
                'start_time'         => '08:00:00',
                'end_time'           => '16:00:00',
                'is_overnight'       => 0,
                'break_start'        => null,
                'break_duration_min' => 0,
                'late_tolerance_min' => 0,
                'is_active'          => 1,
                'created_at'         => self::NOW,
            ],
            [
                'id'                 => 2,
                'code'               => 'MALAM',
                'name'               => 'Shift Malam',
                'start_time'         => '22:00:00',
                'end_time'           => '06:00:00',
                'is_overnight'       => 1,
                'break_start'        => null,
                'break_duration_min' => 0,
                'late_tolerance_min' => 0,
                'is_active'          => 1,
                'created_at'         => self::NOW,
            ],
            [
                'id'                 => 3,
                'code'               => 'NONAKTIF',
                'name'               => 'Shift Nonaktif',
                'start_time'         => '09:00:00',
                'end_time'           => '17:00:00',
                'is_overnight'       => 0,
                'break_start'        => null,
                'break_duration_min' => 0,
                'late_tolerance_min' => 0,
                'is_active'          => 0,
                'created_at'         => self::NOW,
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
                'department_id' => 1,
                'join_date'     => '2025-01-01',
                'resign_date'   => null,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 7,
                'employee_no'   => 'E007',
                'pin'           => '1007',
                'name'          => 'Cici Lestari',
                'department_id' => 2,
                'join_date'     => '2025-01-01',
                'resign_date'   => null,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 8,
                'employee_no'   => 'E008',
                'pin'           => '1008',
                'name'          => 'Dedi Kurniawan',
                'department_id' => 1,
                'join_date'     => '2025-01-01',
                'resign_date'   => null,
                'status'        => 'inactive',
                'created_at'    => self::NOW,
            ],
        ]);

        $this->db->table('schedules')->insertBatch([
            $this->scheduleRow(5, '2026-12-01', 1, 0, 'manual'),
            $this->scheduleRow(5, '2026-12-02', 1, 0, 'pattern'),
            $this->scheduleRow(6, '2026-12-01', null, 0, 'manual'),
        ]);
    }

    /**
     * Membersihkan berkas unggahan sementara dan superglobal `$_FILES`.
     */
    protected function tearDown(): void
    {
        foreach ($this->tempUploadPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempUploadPaths = [];
        Services::superglobals()->setFilesArray([]);

        parent::tearDown();
    }

    /**
     * Memastikan tamu dialihkan, role asing ditolak, dan supervisor hanya boleh melihat.
     */
    public function testAccessIsLimitedAndSupervisorIsReadOnly(): void
    {
        $this->get('schedules')->assertRedirectTo('/login');
        $this->getWithSession('schedules', 'staff')->assertStatus(403);
        $this->getWithSession('schedules', 'hr')->assertStatus(200);
        $this->getWithSession('schedules', 'supervisor', 1)->assertStatus(200);

        $forbidden = $this->postWithCsrf(
            'schedules',
            $this->payload(['employee_ids' => ['5']]),
            $this->authSession('supervisor', 1),
        );

        $forbidden->assertStatus(403);
    }

    /**
     * Memastikan grid menampilkan jadwal bulan terpilih dan membatasi supervisor.
     */
    public function testGridShowsScheduleAndSupervisorDepartmentScope(): void
    {
        $admin = $this->getWithSession('schedules?month=2026-12', 'admin');

        $admin->assertStatus(200);
        $admin->assertSee('Desember 2026');
        $admin->assertSee('Andi Pratama');
        $admin->assertSee('Budi Santoso');
        $admin->assertSee('Cici Lestari');
        $admin->assertSee('PAGI');
        $admin->assertSee('OFF');
        $admin->assertSee('Kuas shift');
        $admin->assertSee('Penugasan massal');

        $supervisor = $this->getWithSession('schedules?month=2026-12&department=2', 'supervisor', 1);

        $supervisor->assertStatus(200);
        $supervisor->assertSee('Andi Pratama');
        $supervisor->assertDontSee('Cici Lestari');
        $supervisor->assertDontSee('Kuas shift');
        $supervisor->assertDontSee('Penugasan massal');
    }

    /**
     * Memastikan penugasan tunggal idempoten dan hanya mengantrekan sekali.
     */
    public function testSingleAssignmentIsIdempotentAndEnqueuesOnce(): void
    {
        $payload = $this->payload([
            'employee_ids'     => ['5'],
            'date_from'        => '2026-12-03',
            'date_to'          => '2026-12-03',
            'shift_id'         => '2',
            'override_holiday' => '1',
        ]);

        $first = $this->postWithCsrf('schedules', $payload, $this->authSession('hr'));

        $first->assertRedirect();
        $this->assertStringContainsString('month=2026-12', (string) $first->getRedirectUrl());

        $row = $this->schedule(5, '2026-12-03');

        $this->assertNotNull($row);
        $this->assertSame(2, (int) $row['shift_id']);
        $this->assertSame(1, (int) $row['override_holiday']);
        $this->assertSame('manual', $row['source']);
        $this->assertSame(['5|2026-12-03|schedule'], $this->queuedRows());

        $second = $this->postWithCsrf('schedules', $payload, $this->authSession('hr'));

        $second->assertRedirect();
        $this->assertSame(1, $this->db->table('schedules')
            ->where('employee_id', 5)
            ->where('work_date', '2026-12-03')
            ->countAllResults());
        $this->assertSame(['5|2026-12-03|schedule'], $this->queuedRows());
    }

    /**
     * Memastikan perubahan jadwal pola menjadi manual menimpa sumber dan mengantrekan.
     */
    public function testChangingPatternScheduleWritesManualAndEnqueues(): void
    {
        $result = $this->postWithCsrf(
            'schedules',
            $this->payload([
                'employee_ids' => ['5'],
                'date_from'    => '2026-12-02',
                'date_to'      => '2026-12-02',
                'shift_id'     => '2',
            ]),
            $this->authSession('admin'),
        );

        $result->assertRedirect();

        $row = $this->schedule(5, '2026-12-02');

        $this->assertNotNull($row);
        $this->assertSame(2, (int) $row['shift_id']);
        $this->assertSame('manual', $row['source']);
        $this->assertSame(['5|2026-12-02|schedule'], $this->queuedRows());
    }

    /**
     * Memastikan penugasan OFF pada jadwal yang sudah ada meng-enqueue
     * pasangan itu saja sebagai penghapusan jadwal.
     */
    public function testAssigningOffToExistingScheduleEnqueuesOnlyThatPair(): void
    {
        $result = $this->postWithCsrf(
            'schedules',
            $this->payload([
                'employee_ids' => ['5'],
                'date_from'    => '2026-12-01',
                'date_to'      => '2026-12-01',
                'shift_id'     => 'off',
            ]),
            $this->authSession('hr'),
        );

        $result->assertRedirect();

        $row = $this->schedule(5, '2026-12-01');

        $this->assertNotNull($row);
        $this->assertNull($row['shift_id']);
        $this->assertSame('manual', $row['source']);
        $this->assertSame(['5|2026-12-01|schedule'], $this->queuedRows());
    }

    /**
     * Memastikan penugasan massal memakai departemen dan mendukung sel OFF eksplisit.
     */
    public function testBulkAssignmentByDepartmentAndExplicitOff(): void
    {
        $bulk = $this->postWithCsrf(
            'schedules',
            $this->payload([
                'employee_ids'  => [],
                'department_id' => '1',
                'date_from'     => '2026-12-05',
                'date_to'       => '2026-12-06',
                'shift_id'      => '1',
            ]),
            $this->authSession('hr'),
        );

        $bulk->assertRedirect();

        $this->assertSame(4, $this->db->table('schedules')
            ->whereIn('employee_id', [5, 6])
            ->whereIn('work_date', ['2026-12-05', '2026-12-06'])
            ->countAllResults());
        $this->assertSame(0, $this->db->table('schedules')
            ->where('employee_id', 7)
            ->where('work_date >=', '2026-12-05')
            ->countAllResults());
        $this->assertSame(0, $this->db->table('schedules')
            ->where('employee_id', 8)
            ->where('work_date >=', '2026-12-05')
            ->countAllResults());

        $off = $this->postWithCsrf(
            'schedules',
            $this->payload([
                'employee_ids'  => ['7'],
                'department_id' => '',
                'date_from'     => '2026-12-07',
                'date_to'       => '2026-12-07',
                'shift_id'      => 'off',
            ]),
            $this->authSession('hr'),
        );

        $off->assertRedirect();

        $row = $this->schedule(7, '2026-12-07');

        $this->assertNotNull($row);
        $this->assertNull($row['shift_id']);
        $this->assertSame('manual', $row['source']);
        $this->assertSame([
            '5|2026-12-05|schedule',
            '6|2026-12-05|schedule',
            '5|2026-12-06|schedule',
            '6|2026-12-06|schedule',
            '7|2026-12-07|schedule',
        ], $this->queuedRows());
    }

    /**
     * Memastikan input jadwal yang tidak sah ditolak sebelum menyentuh database.
     */
    public function testInvalidAssignmentsAreRejected(): void
    {
        $cases = [
            ['date_from' => '2026-02-31', 'date_to' => '2026-02-31'],
            ['date_from' => '2026-12-10', 'date_to' => '2026-12-09'],
            ['shift_id' => '3'],
            ['employee_ids' => ['7'], 'department_id' => '1'],
            ['employee_ids' => [], 'department_id' => ''],
            ['employee_ids' => ['8']],
        ];

        foreach ($cases as $overrides) {
            $result = $this->postWithCsrf(
                'schedules',
                $this->payload($overrides),
                $this->authSession('admin'),
            );

            $result->assertRedirect();
            $result->assertSessionHas('error');
        }

        $this->assertSame(0, $this->db->table('schedules')
            ->where('work_date >=', '2026-12-08')
            ->countAllResults());
        $this->assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan grid 200 pegawai x 31 hari tetap dirender di bawah 3 detik.
     */
    public function testGridRendersTwoHundredEmployeesUnderThreeSeconds(): void
    {
        $this->db->table('departments')->insert([
            'id'         => 3,
            'parent_id'  => null,
            'code'       => 'GDG',
            'name'       => 'Gudang',
            'created_at' => self::NOW,
        ]);

        $employees = [];

        for ($index = 0; $index < 200; $index++) {
            $employees[] = [
                'employee_no'   => 'G' . str_pad((string) $index, 4, '0', STR_PAD_LEFT),
                'pin'           => '2' . str_pad((string) $index, 4, '0', STR_PAD_LEFT),
                'name'          => 'Pegawai Gudang ' . $index,
                'department_id' => 3,
                'join_date'     => '2025-01-01',
                'resign_date'   => null,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ];
        }

        $this->db->table('employees')->insertBatch($employees);

        $start  = microtime(true);
        $result = $this->getWithSession('schedules?month=2026-12&department=3', 'hr');
        $elapsed = microtime(true) - $start;

        $result->assertStatus(200);
        $result->assertSee('Pegawai Gudang 0');
        $result->assertSee('Pegawai Gudang 199');
        $this->assertLessThan(3.0, $elapsed, 'Grid 200 pegawai x 31 hari harus tampil di bawah 3 detik.');
    }

    /**
     * Memastikan klik sel (paint) menyimpan jadwal, menolak supervisor, dan
     * meminta konfirmasi saat mencat shift non-OFF pada tanggal libur.
     */
    public function testPaintSavesCellAndHandlesHolidayConfirmation(): void
    {
        $this->db->table('holidays')->insert([
            'holiday_date'  => '2026-12-25',
            'name'          => 'Hari Raya',
            'type'          => 'national',
            'department_id' => null,
            'created_at'    => self::NOW,
        ]);

        $forbidden = $this->postWithCsrf(
            'schedules/paint',
            ['employee_id' => '5', 'work_date' => '2026-12-10', 'shift_id' => '1'],
            $this->authSession('supervisor', 1),
        );
        $forbidden->assertStatus(403);

        $saved = $this->postWithCsrf(
            'schedules/paint',
            ['employee_id' => '5', 'work_date' => '2026-12-10', 'shift_id' => '1'],
            $this->authSession('hr'),
        );
        $saved->assertStatus(200);
        $saved->assertJSONFragment(['status' => 'saved']);
        $row = $this->db->table('schedules')->where('employee_id', 5)->where('work_date', '2026-12-10')->get()->getRowArray();
        self::assertIsArray($row);
        $this->assertSame(1, (int) $row['shift_id']);
        $this->assertSame('manual', (string) $row['source']);

        $confirm = $this->postWithCsrf(
            'schedules/paint',
            ['employee_id' => '5', 'work_date' => '2026-12-25', 'shift_id' => '1'],
            $this->authSession('admin'),
        );
        $confirm->assertStatus(200);
        $confirm->assertJSONFragment(['status' => 'confirm_override']);
        $this->assertNull($this->schedule(5, '2026-12-25'));

        $confirmed = $this->postWithCsrf(
            'schedules/paint',
            ['employee_id' => '5', 'work_date' => '2026-12-25', 'shift_id' => '1', 'confirmed_override' => '1'],
            $this->authSession('admin'),
        );
        $confirmed->assertStatus(200);
        $confirmed->assertJSONFragment(['status' => 'saved']);
        $holidayRow = $this->db->table('schedules')->where('employee_id', 5)->where('work_date', '2026-12-25')->get()->getRowArray();
        self::assertIsArray($holidayRow);
        $this->assertSame(1, (int) $holidayRow['override_holiday']);

        $queued = $this->queuedRows();
        $this->assertContains('5|2026-12-10|schedule', $queued);
        $this->assertContains('5|2026-12-25|schedule', $queued);
    }

    /**
     * Memastikan Terapkan Default Hari hanya mengisi sel kosong dan
     * mengantrekan hanya pasangan yang baru dibuat.
     */
    public function testApplyDefaultsFillsOnlyEmptyCellsAndEnqueuesChanges(): void
    {
        // Beri hari default Sen-Jum pada shift PAGI (id 1).
        $this->db->table('shifts')->where('id', 1)->update(['default_days' => '12345', 'updated_at' => self::NOW]);

        $forbidden = $this->postWithCsrf(
            'schedules/apply-defaults',
            ['month' => '2026-12'],
            $this->authSession('supervisor', 1),
        );
        $forbidden->assertStatus(403);

        // Isi sebagian sel agar terbukti tidak ditimpa.
        $this->db->table('schedules')->insert($this->scheduleRow(5, '2026-12-07', 2, 0, 'manual')); // Senin, sudah ada
        $this->db->table('schedules')->insert($this->scheduleRow(6, '2026-12-05', null, 0, 'manual')); // Sabtu OFF manual, tetap tidak diubah

        $response = $this->postWithCsrf(
            'schedules/apply-defaults',
            ['month' => '2026-12', 'department_id' => '1'],
            $this->authSession('admin'),
        );

        $response->assertRedirectTo(site_url('schedules?month=2026-12&department=1'));

        // Sel kosong di hari default (Selasa) terisi shift default (PAGI id 1).
        $tue = $this->schedule(5, '2026-12-08');
        self::assertIsArray($tue);
        $this->assertSame(1, (int) $tue['shift_id']);
        $this->assertSame('manual', (string) $tue['source']);

        // Sel yang sudah berisi tidak berubah.
        $existing = $this->schedule(5, '2026-12-07');
        self::assertIsArray($existing);
        $this->assertSame(2, (int) $existing['shift_id']);

        $offManual = $this->schedule(6, '2026-12-05');
        self::assertIsArray($offManual);
        $this->assertNull($offManual['shift_id']);

        // Weekend (Minggu) tanpa default tidak dibuat.
        $this->assertNull($this->schedule(5, '2026-12-06'));

        $queued = $this->queuedRows();
        $this->assertContains('5|2026-12-08|schedule', $queued);
        $this->assertNotContains('5|2026-12-07|schedule', $queued);
        $this->assertNotContains('6|2026-12-05|schedule', $queued);
    }

    /**
     * Memastikan apply default tidak menulis apa pun saat tidak ada default
     * dan tidak mengisi tanggal libur yang berlaku.
     */
    public function testApplyDefaultsSkipsHolidayAndRequiresDefaults(): void
    {
        // Tanpa default_days terisi => tidak ada penulisan.
        $noDefault = $this->postWithCsrf(
            'schedules/apply-defaults',
            ['month' => '2026-12', 'department_id' => '1'],
            $this->authSession('hr'),
        );
        $noDefault->assertRedirectTo(site_url('schedules?month=2026-12&department=1'));
        $this->assertSame([], $this->queuedRows());
        $this->assertNull($this->schedule(5, '2026-12-07'));

        // Set default Sen-Jum, lalu tandai 2026-12-07 (Senin) sebagai libur global.
        $this->db->table('shifts')->where('id', 1)->update(['default_days' => '12345', 'updated_at' => self::NOW]);
        $this->db->table('holidays')->insert([
            'holiday_date'  => '2026-12-07',
            'name'          => 'Libur Uji',
            'type'          => 'national',
            'department_id' => null,
            'created_at'    => self::NOW,
        ]);

        $response = $this->postWithCsrf(
            'schedules/apply-defaults',
            ['month' => '2026-12', 'department_id' => '1'],
            $this->authSession('hr'),
        );
        $response->assertRedirectTo(site_url('schedules?month=2026-12&department=1'));

        // Tanggal libur tidak diisi default.
        $this->assertNull($this->schedule(5, '2026-12-07'));
        // Hari kerja non-libur tetap diisi.
        $tue = $this->schedule(5, '2026-12-08');
        self::assertIsArray($tue);
        $this->assertSame(1, (int) $tue['shift_id']);
    }

    /**
     * Memastikan bulan tidak valid ditolak tanpa menulis jadwal atau antrean.
     */
    public function testApplyDefaultsRejectsInvalidMonth(): void
    {
        $this->db->table('shifts')->where('id', 1)->update(['default_days' => '12345', 'updated_at' => self::NOW]);

        $response = $this->postWithCsrf(
            'schedules/apply-defaults',
            ['month' => '2026-13', 'department_id' => '1'],
            $this->authSession('admin'),
        );

        $response->assertRedirectTo(site_url('schedules?month=2026-13&department=1'));
        $this->assertSame([], $this->queuedRows());
        $this->assertNull($this->schedule(5, '2026-12-07'));
    }

    /**
     * Membuat file XLSX sementara dari baris sheet pertama dan mendaftarkannya untuk dibersihkan.
     *
     * @param list<list<string|int|float|null>> $rows baris sheet pertama
     *
     * @return string path absolut file `.xlsx` sementara
     */
    private function makeXlsxFile(array $rows): string
    {
        $path                     = SimpleXlsx::write([['name' => 'Jadwal', 'rows' => $rows]]);
        $this->tempUploadPaths[]  = $path;

        return $path;
    }

    /**
     * Menyisipkan file XLSX ke superglobal `$_FILES` yang dibaca `FileCollection` CI4.
     *
     * `UploadedFile::isValid()` tidak dipakai aplikasi karena `is_uploaded_file()`
     * selalu false pada CLI; controller memeriksa `getError() === UPLOAD_ERR_OK`.
     *
     * @param string $path path file xlsx yang ada di disk
     * @param string $name nama file yang dilaporkan klien
     */
    private function attachXlsx(string $path, string $name = 'jadwal.xlsx'): void
    {
        if (! in_array($path, $this->tempUploadPaths, true)) {
            $this->tempUploadPaths[] = $path;
        }

        Services::superglobals()->setFilesArray([
            'schedule_file' => [
                'name'     => $name,
                'type'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'size'     => filesize($path),
                'tmp_name' => $path,
                'error'    => UPLOAD_ERR_OK,
            ],
        ]);
    }

    /**
     * Menyisipkan isi berkas mentah apa pun sebagai unggahan `schedule_file`.
     *
     * @param string $content      isi berkas
     * @param string $name         nama file yang dilaporkan klien
     * @param string $reportedType MIME yang dilaporkan klien (bukan hasil finfo server)
     */
    private function attachRawUpload(string $content, string $name, string $reportedType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sch_upload_');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->tempUploadPaths[] = $path;

        Services::superglobals()->setFilesArray([
            'schedule_file' => [
                'name'     => $name,
                'type'     => $reportedType,
                'size'     => strlen($content),
                'tmp_name' => $path,
                'error'    => UPLOAD_ERR_OK,
            ],
        ]);
    }

    /**
     * Mengirim POST ke endpoint import jadwal dengan CSRF valid.
     *
     * @param array<string, mixed> $form          field form POST
     * @param string               $role          role sesi pengguna
     * @param int|null             $sessionDeptId departemen pada sesi (untuk supervisor)
     *
     * @return TestResponse respons HTTP
     */
    private function postImport(array $form, string $role = 'hr', ?int $sessionDeptId = null): TestResponse
    {
        return $this->postWithCsrf('schedules/import', $form, $this->authSession($role, $sessionDeptId));
    }

    /**
     * Menyusun data form penugasan jadwal yang valid.
     *
     * @param array<string, mixed> $overrides nilai yang diganti
     *
     * @return array<string, mixed> data form lengkap
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'employee_ids'     => ['5'],
            'department_id'    => '1',
            'date_from'        => '2026-12-03',
            'date_to'          => '2026-12-03',
            'shift_id'         => '1',
            'override_holiday' => '0',
            'month'            => '2026-12',
        ], $overrides);
    }

    /**
     * Menyusun satu baris jadwal untuk fixture.
     *
     * @param int      $employeeId ID pegawai
     * @param string   $workDate   tanggal kerja
     * @param int|null $shiftId    ID shift, atau null untuk OFF
     * @param int      $override   status bekerja pada hari libur
     * @param string   $source     sumber jadwal
     *
     * @return array<string, mixed> baris siap insert
     */
    private function scheduleRow(
        int $employeeId,
        string $workDate,
        ?int $shiftId,
        int $override,
        string $source,
    ): array {
        return [
            'employee_id'      => $employeeId,
            'work_date'        => $workDate,
            'shift_id'         => $shiftId,
            'override_holiday' => $override,
            'source'           => $source,
            'created_at'       => self::NOW,
            'updated_at'       => null,
        ];
    }

    /**
     * Memastikan template Excel per divisi berisi metadata, header tanggal,
     * prefill jadwal existing (termasuk OFF), dan tidak memuat pegawai divisi lain/nonaktif.
     */
    public function testTemplateDownloadReturnsXlsxPerDivision(): void
    {
        $result = $this->getWithSession('schedules/template?month=2026-12&department_id=1', 'hr');

        $result->assertStatus(200);
        $result->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        // `TestResponse::getBody()` milik DOMParser mengubah output biner menjadi HTML;
        // gunakan body asli pada objek Response.
        $body = (string) $result->response()->getBody();
        self::assertStringStartsWith('PK', $body);

        $tmp = tempnam(sys_get_temp_dir(), 'tpl_check_');
        self::assertIsString($tmp);
        file_put_contents($tmp, $body);
        $this->tempUploadPaths[] = $tmp;

        $matrix = SimpleXlsx::readFirstSheet($tmp);
        self::assertSame('Bulan', $matrix[0][0]);
        self::assertSame('2026-12', $matrix[0][1]);
        self::assertSame('Departemen ID', $matrix[1][0]);
        self::assertSame('1', (string) $matrix[1][1]);
        self::assertSame(['employee_id', 'employee_no', 'nama'], array_slice($matrix[4], 0, 3));
        self::assertSame('2026-12-01', $matrix[4][3]);
        self::assertSame('2026-12-31', $matrix[4][33]);

        $byEmployee = [];
        foreach (array_slice($matrix, 5) as $row) {
            $byEmployee[(int) ($row[0] ?? 0)] = $row;
        }
        self::assertArrayHasKey(5, $byEmployee);
        self::assertArrayHasKey(6, $byEmployee);
        self::assertArrayNotHasKey(7, $byEmployee, 'Pegawai divisi lain tidak boleh ada di template divisi 1.');
        self::assertArrayNotHasKey(8, $byEmployee, 'Pegawai nonaktif tidak boleh ada di template.');

        self::assertSame('PAGI', $byEmployee[5][3]);
        self::assertSame('PAGI', $byEmployee[5][4]);
        self::assertNull($byEmployee[5][5]);
        self::assertSame('OFF', $byEmployee[6][3]);

        $headers = array_map('strval', $matrix[4]);
        $dateIdx = array_search('2026-12-05', $headers, true);
        self::assertIsInt($dateIdx);
        self::assertNull($byEmployee[5][$dateIdx] ?? null);
    }

    /**
     * Download template wajib departemen terdaftar dan bulan valid; supervisor/staff ditolak.
     */
    public function testTemplateRequiresValidDepartmentAndMonthAndRole(): void
    {
        $missingDept = $this->getWithSession('schedules/template?month=2026-12', 'hr');
        $missingDept->assertRedirect();
        $missingDept->assertSessionHas('error');

        $unknownDept = $this->getWithSession('schedules/template?month=2026-12&department_id=999', 'hr');
        $unknownDept->assertRedirect();
        $unknownDept->assertSessionHas('error');

        $badMonth = $this->getWithSession('schedules/template?month=2026-13&department_id=1', 'hr');
        $badMonth->assertRedirect();
        $badMonth->assertSessionHas('error');

        $this->getWithSession('schedules/template?month=2026-12&department_id=1', 'supervisor', 1)->assertStatus(403);
        $this->getWithSession('schedules/template?month=2026-12&department_id=1', 'staff')->assertStatus(403);
    }

    /**
     * Guest tanpa sesi diarahkan ke halaman login untuk kedua endpoint template dan import.
     */
    public function testTemplateAndImportRedirectGuestToLogin(): void
    {
        $this->get('schedules/template?month=2026-12&department_id=1')->assertRedirectTo('/login');
        $this->postWithCsrf('schedules/import', ['month' => '2026-12', 'department_id' => '1'], [])
            ->assertRedirectTo('/login');
    }

    /**
     * Upload import hanya untuk admin/HR; supervisor/staff ditolak filter role.
     */
    public function testImportForbiddenForSupervisorAndStaff(): void
    {
        $path = $this->makeXlsxFile([
            ['employee_id', 'employee_no', 'nama', '2026-12-10'],
            [5, 'E005', 'Andi Pratama', 'MALAM'],
        ]);

        foreach ([['supervisor', 1], ['staff', null]] as [$role, $dept]) {
            $this->attachXlsx($path);
            $result = $this->postImport(['month' => '2026-12', 'department_id' => '1'], (string) $role, $dept !== null ? (int) $dept : null);
            $result->assertStatus(403);
        }

        $this->assertNull($this->schedule(5, '2026-12-10'));
    }

    /**
     * Upload tanpa departemen, departemen tidak dikenal, atau bulan salah ditolak.
     */
    public function testImportRejectsMissingOrInvalidTargetDepartmentAndMonth(): void
    {
        $path = $this->makeXlsxFile([
            ['employee_id', 'employee_no', 'nama', '2026-12-10'],
            [5, 'E005', 'Andi Pratama', 'MALAM'],
        ]);

        $this->attachXlsx($path);
        $noDept = $this->postImport(['month' => '2026-12']);
        $noDept->assertRedirect();
        $noDept->assertSessionHas('error');

        $this->attachXlsx($path);
        $noMonth = $this->postImport(['department_id' => '1']);
        $noMonth->assertRedirect();
        $noMonth->assertSessionHas('error');

        $this->attachXlsx($path);
        $unknownDept = $this->postImport(['month' => '2026-12', 'department_id' => '999']);
        $unknownDept->assertRedirect();
        $unknownDept->assertSessionHas('warning');

        $this->assertNull($this->schedule(5, '2026-12-10'));
        self::assertSame([], $this->queuedRows());
    }

    /**
     * Import mengisi/mereplace sel terisi, melewati sel kosong, dan hanya mengantrekan
     * pasangan yang benar-benar berubah tanpa menyentuh `attendance_daily` maupun `raw_logs`.
     */
    public function testImportExcelAppliesAndReplacesChangedCellsOnly(): void
    {
        $this->db->table('attendance_daily')->insert([
            'employee_id'        => 5,
            'work_date'          => '2026-12-01',
            'shift_id'           => 1,
            'status'             => 'HADIR',
            'is_manual_override' => 1,
            'is_locked'          => 1,
            'calculated_at'      => self::NOW,
            'created_at'         => self::NOW,
        ]);

        $path = $this->makeXlsxFile([
            ['Bulan', '2026-12'],
            ['Departemen ID', 1],
            ['Petunjuk', 'Isi kode shift atau OFF'],
            [],
            ['employee_id', 'employee_no', 'nama', '2026-12-01', '2026-12-02', '2026-12-03'],
            [5, 'E005', 'Andi Pratama', 'MALAM', '', 'PAGI'],
            [6, 'E006', 'Budi Santoso', 'OFF', '', 'OFF'],
        ]);
        $this->attachXlsx($path);

        $result = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $result->assertRedirect();
        $result->assertSessionHas('success');
        $flash = (string) session()->getFlashdata('success');
        self::assertStringContainsString('2 sel ditulis', $flash);
        self::assertStringContainsString('2 sel sudah sesuai/dilewati', $flash);

        $row01 = $this->schedule(5, '2026-12-01');
        self::assertNotNull($row01);
        self::assertSame(2, (int) $row01['shift_id']);
        self::assertSame('manual', (string) $row01['source']);

        $row02 = $this->schedule(5, '2026-12-02');
        self::assertNotNull($row02);
        self::assertSame(1, (int) $row02['shift_id']);
        self::assertSame('pattern', (string) $row02['source']);

        $row03 = $this->schedule(5, '2026-12-03');
        self::assertNotNull($row03);
        self::assertSame(1, (int) $row03['shift_id']);

        $rowBudi01 = $this->schedule(6, '2026-12-01');
        self::assertNotNull($rowBudi01);
        self::assertNull($rowBudi01['shift_id']);
        self::assertNull($this->schedule(6, '2026-12-03'));

        $attendance = $this->db->table('attendance_daily')->get()->getResultArray();
        self::assertCount(1, $attendance);
        self::assertSame('HADIR', (string) $attendance[0]['status']);
        self::assertSame(1, (int) $attendance[0]['is_locked']);
        self::assertSame(1, (int) $attendance[0]['is_manual_override']);

        self::assertSame(['5|2026-12-01|schedule', '5|2026-12-03|schedule'], $this->queuedRows());
    }

    /**
     * Kode shift yang sama tetapi `source` masih `pattern` tetap dikonversi ke `manual`
     * dan diantrekan, sedangkan sel yang benar-benar identik tidak ditulis ulang.
     */
    public function testImportConvertsPatternSourceAndSkipsIdenticalManualCells(): void
    {
        $path = $this->makeXlsxFile([
            ['employee_id', 'employee_no', 'nama', '2026-12-01', '2026-12-02'],
            [5, 'E005', 'Andi Pratama', 'pagi', 'PAGI'],
        ]);
        $this->attachXlsx($path);

        $result = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $result->assertSessionHas('success');
        $flash = (string) session()->getFlashdata('success');
        self::assertStringContainsString('1 sel ditulis', $flash);
        self::assertStringContainsString('1 sel sudah sesuai/dilewati', $flash);

        $patternRow = $this->schedule(5, '2026-12-02');
        self::assertNotNull($patternRow);
        self::assertSame('manual', (string) $patternRow['source']);
        self::assertSame(['5|2026-12-02|schedule'], $this->queuedRows());
    }

    /**
     * Metadata Bulan/Departemen ID yang tidak cocok menolak seluruh file;
     * bila baris metadata dihapus, file tetap dapat diimpor.
     */
    public function testImportMetadataMismatchRejectedWholeFileAndOptionalMetadataAllowed(): void
    {
        $wrongMonth = $this->makeXlsxFile([
            ['Bulan', '2026-11'],
            ['Departemen ID', 1],
            ['employee_id', 'employee_no', 'nama', '2026-12-10'],
            [5, 'E005', 'Andi Pratama', 'MALAM'],
        ]);
        $this->attachXlsx($wrongMonth);
        $r1 = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $r1->assertSessionHas('warning');
        self::assertNull($this->schedule(5, '2026-12-10'));

        $wrongDept = $this->makeXlsxFile([
            ['Bulan', '2026-12'],
            ['Departemen ID', 2],
            ['employee_id', 'employee_no', 'nama', '2026-12-10'],
            [7, 'E007', 'Cici Lestari', 'PAGI'],
        ]);
        $this->attachXlsx($wrongDept);
        $r2 = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $r2->assertSessionHas('warning');
        self::assertNull($this->schedule(7, '2026-12-10'));

        $noMeta = $this->makeXlsxFile([
            ['employee_id', 'employee_no', 'nama', '2026-12-10'],
            [5, 'E005', 'Andi Pratama', 'MALAM'],
        ]);
        $this->attachXlsx($noMeta);
        $r3 = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $r3->assertSessionHas('success');
        $row = $this->schedule(5, '2026-12-10');
        self::assertNotNull($row);
        self::assertSame(2, (int) $row['shift_id']);
    }

    /**
     * Pegawai divisi lain, nonaktif, atau `employee_id` tidak valid dilaporkan per baris
     * tanpa menggagalkan baris valid lain pada departemen tujuan.
     */
    public function testImportLimitsEmployeesToActiveTargetDepartmentPerRow(): void
    {
        $path = $this->makeXlsxFile([
            ['employee_id', 'employee_no', 'nama', '2026-12-10'],
            [7, 'E007', 'Cici Lestari', 'PAGI'],
            [8, 'E008', 'Dedi Kurniawan', 'PAGI'],
            ['abc', '-', 'Bukan Angka', 'PAGI'],
            [999, 'E999', 'Tidak Ada', 'PAGI'],
            [5, 'E005', 'Andi Pratama', 'MALAM'],
        ]);
        $this->attachXlsx($path);

        $result = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $result->assertSessionHas('warning');
        $errors = session()->getFlashdata('import_errors');
        self::assertIsArray($errors);
        self::assertCount(4, $errors);
        self::assertSame(2, $errors[0]['line']);
        self::assertSame(4, $errors[2]['line']);

        self::assertNull($this->schedule(7, '2026-12-10'));
        self::assertNull($this->schedule(8, '2026-12-10'));
        $valid = $this->schedule(5, '2026-12-10');
        self::assertNotNull($valid);
        self::assertSame(2, (int) $valid['shift_id']);
        self::assertSame(['5|2026-12-10|schedule'], $this->queuedRows());

        // Pegawai divisi 2 boleh diimpor bila departemen tujuan form adalah divisi 2.
        $pathDept2 = $this->makeXlsxFile([
            ['Bulan', '2026-12'],
            ['Departemen ID', 2],
            ['employee_id', 'employee_no', 'nama', '2026-12-10'],
            [7, 'E007', 'Cici Lestari', 'PAGI'],
        ]);
        $this->attachXlsx($pathDept2);
        $okDept2 = $this->postImport(['month' => '2026-12', 'department_id' => '2']);
        $okDept2->assertSessionHas('success');
        self::assertNotNull($this->schedule(7, '2026-12-10'));
    }

    /**
     * Kode shift tidak dikenal/nonaktif menghasilkan error per sel, sedangkan sel valid
     * lain pada baris yang sama (termasuk kode huruf kecil) tetap diproses.
     */
    public function testImportReportsShiftCodeErrorsPerCellAndKeepsValidCells(): void
    {
        $path = $this->makeXlsxFile([
            ['employee_id', 'employee_no', 'nama', '2026-12-04', '2026-12-05', '2026-12-06'],
            [5, 'E005', 'Andi Pratama', 'NONAKTIF', 'XYZ', 'malam'],
        ]);
        $this->attachXlsx($path);

        $result = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $result->assertSessionHas('warning');
        $errors = session()->getFlashdata('import_errors');
        self::assertIsArray($errors);
        self::assertCount(2, $errors);
        self::assertSame('2026-12-04', $errors[0]['date']);
        self::assertSame('2026-12-05', $errors[1]['date']);

        self::assertNull($this->schedule(5, '2026-12-04'));
        self::assertNull($this->schedule(5, '2026-12-05'));
        $valid = $this->schedule(5, '2026-12-06');
        self::assertNotNull($valid);
        self::assertSame(2, (int) $valid['shift_id']);
    }

    /**
     * OFF mengosongkan baris existing (diantrekan), noop pada sel tanpa jadwal,
     * dan sel kosong tidak mengubah jadwal yang sudah ada.
     */
    public function testImportOffClearsExistingAndNoopOnBlankSchedule(): void
    {
        $this->db->table('schedules')->insert($this->scheduleRow(5, '2026-12-11', 2, 0, 'manual'));

        $path = $this->makeXlsxFile([
            ['employee_id', 'employee_no', 'nama', '2026-12-01', '2026-12-11', '2026-12-12'],
            [5, 'E005', 'Andi Pratama', 'off', '', '-'],
        ]);
        $this->attachXlsx($path);

        $result = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $result->assertSessionHas('success');
        $flash = (string) session()->getFlashdata('success');
        self::assertStringContainsString('1 sel ditulis', $flash);

        $cleared = $this->schedule(5, '2026-12-01');
        self::assertNotNull($cleared);
        self::assertNull($cleared['shift_id']);
        self::assertSame(0, (int) $cleared['override_holiday']);

        $kept = $this->schedule(5, '2026-12-11');
        self::assertNotNull($kept);
        self::assertSame(2, (int) $kept['shift_id']);

        self::assertNull($this->schedule(5, '2026-12-12'));
        self::assertSame(['5|2026-12-01|schedule'], $this->queuedRows());
    }

    /**
     * Shift non-OFF pada libur ditolak tanpa override dan diterima dengan override;
     * libur departemen lain tidak memblokir departemen tujuan.
     */
    public function testImportRejectsHolidayWithoutOverrideAndRespectsDepartmentScope(): void
    {
        $this->db->table('holidays')->insertBatch([
            [
                'holiday_date'  => '2026-12-07',
                'name'          => 'Libur Nasional Uji',
                'type'          => 'national',
                'department_id' => null,
                'created_at'    => self::NOW,
            ],
            [
                'holiday_date'  => '2026-12-08',
                'name'          => 'Libur Khusus SDM',
                'type'          => 'national',
                'department_id' => 2,
                'created_at'    => self::NOW,
            ],
        ]);

        $path = $this->makeXlsxFile([
            ['employee_id', 'employee_no', 'nama', '2026-12-07', '2026-12-08'],
            [5, 'E005', 'Andi Pratama', 'PAGI', 'PAGI'],
        ]);
        $this->attachXlsx($path);
        $result = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $result->assertSessionHas('warning');

        self::assertNull($this->schedule(5, '2026-12-07'), 'Libur global harus ditolak tanpa override.');
        $otherDeptHoliday = $this->schedule(5, '2026-12-08');
        self::assertNotNull($otherDeptHoliday, 'Libur departemen lain tidak berlaku untuk pegawai divisi 1.');
        self::assertSame(0, (int) $otherDeptHoliday['override_holiday']);

        $pathOverride = $this->makeXlsxFile([
            ['employee_id', 'employee_no', 'nama', '2026-12-07'],
            [5, 'E005', 'Andi Pratama', 'PAGI'],
        ]);
        $this->attachXlsx($pathOverride);
        $result2 = $this->postImport(['month' => '2026-12', 'department_id' => '1', 'override_holiday' => '1']);
        $result2->assertSessionHas('success');

        $row = $this->schedule(5, '2026-12-07');
        self::assertNotNull($row);
        self::assertSame(1, (int) $row['shift_id']);
        self::assertSame(1, (int) $row['override_holiday']);
    }

    /**
     * Header tanggal menerima serial tanggal Excel, dan kolom di luar bulan target diabaikan.
     */
    public function testImportSupportsExcelSerialDateHeaderAndIgnoresOutsideMonth(): void
    {
        $epoch  = new DateTimeImmutable('1899-12-30');
        $serial = (int) (((new DateTimeImmutable('2026-12-10'))->getTimestamp() - $epoch->getTimestamp()) / 86400);

        $path = $this->makeXlsxFile([
            ['employee_id', 'employee_no', 'nama', $serial, '2026-11-30'],
            [5, 'E005', 'Andi Pratama', 'MALAM', 'MALAM'],
        ]);
        $this->attachXlsx($path);

        $result = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $result->assertSessionHas('success');
        $row = $this->schedule(5, '2026-12-10');
        self::assertNotNull($row);
        self::assertSame(2, (int) $row['shift_id']);
        self::assertNull($this->schedule(5, '2026-11-30'));
    }

    /**
     * Berkas non-.xlsx, MIME tidak sesuai, berkas kosong, atau ukuran > 5 MB ditolak di controller.
     */
    public function testImportRejectsUnsafeFilesBeforeParsing(): void
    {
        // 1. Tidak ada file
        $noFile = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $noFile->assertSessionHas('error');

        // 2. Ekstensi .csv
        $this->attachRawUpload("employee_id,nama\n5,Andi\n", 'jadwal.csv', 'text/csv');
        $csv = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $csv->assertSessionHas('error');
        self::assertStringContainsString('.xlsx', (string) session()->getFlashdata('error'));

        // 3. Ekstensi .xlsx tetapi isi teks biasa (MIME finfo text/plain)
        $this->attachRawUpload('ini bukan isi excel', 'palsu.xlsx');
        $fakeMime = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $fakeMime->assertSessionHas('error');

        // 4. Ukuran > 5 MB (diperiksa sebelum finfo membaca isi)
        $oversized = 'PK' . str_repeat("\0", 5 * 1024 * 1024 + 100);
        $this->attachRawUpload($oversized, 'besar.xlsx');
        $tooBig = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $tooBig->assertSessionHas('error');
        self::assertStringContainsString('5 MB', (string) session()->getFlashdata('error'));

        // 5. File berukuran 0 byte
        $this->attachRawUpload('', 'kosong.xlsx');
        $empty = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $empty->assertSessionHas('error');

        self::assertSame(3, $this->db->table('schedules')->countAllResults());
        self::assertSame([], $this->queuedRows());
    }

    /**
     * File .xlsx dengan arsip zip rusak tidak menyebabkan error fatal maupun penulisan parsial.
     */
    public function testImportHandlesCorruptedZipGracefully(): void
    {
        // Buat zip valid lalu rusak entry penting (ganti nama workbook.xml di dalam arsip zip).
        $validPath = $this->makeXlsxFile([
            ['employee_id', 'employee_no', 'nama', '2026-12-10'],
            [5, 'E005', 'Andi Pratama', 'MALAM'],
        ]);
        $brokenPath = tempnam(sys_get_temp_dir(), 'broken_xlsx_');
        self::assertIsString($brokenPath);
        copy($validPath, $brokenPath);
        $this->tempUploadPaths[] = $brokenPath;

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($brokenPath));
        $zip->deleteName('xl/workbook.xml');
        $zip->close();

        $this->attachXlsx($brokenPath);
        $result = $this->postImport(['month' => '2026-12', 'department_id' => '1']);
        $result->assertRedirect();
        $result->assertSessionHas('warning');

        self::assertNull($this->schedule(5, '2026-12-10'));
        self::assertSame([], $this->queuedRows());
    }

    /**
     * Grid menandai header tanggal merah untuk akhir pekan/libur, mengisi `data-holiday`
     * sesuai lingkup libur pegawai, dan menampilkan indikator dari `attendance_daily`.
     */
    public function testGridShowsRedHolidayHeadersScopedHolidayFlagsAndIndicators(): void
    {
        $this->db->table('holidays')->insertBatch([
            [
                'holiday_date'  => '2026-12-07',
                'name'          => 'Libur Global',
                'type'          => 'national',
                'department_id' => null,
                'created_at'    => self::NOW,
            ],
            [
                'holiday_date'  => '2026-12-08',
                'name'          => 'Libur Divisi 2',
                'type'          => 'national',
                'department_id' => 2,
                'created_at'    => self::NOW,
            ],
        ]);

        $this->db->table('attendance_daily')->insert([
            'employee_id'        => 5,
            'work_date'          => '2026-12-01',
            'shift_id'           => 1,
            'status'             => 'HADIR',
            'late_minutes'       => 15,
            'early_leave_minutes' => 10,
            'is_manual_override' => 0,
            'is_locked'          => 0,
            'calculated_at'      => self::NOW,
            'created_at'         => self::NOW,
        ]);

        $deptOne = $this->getWithSession('schedules?month=2026-12&department=1', 'hr');
        $deptOne->assertStatus(200);
        $htmlOne = (string) $deptOne->getBody();
        self::assertStringContainsString('schedule-day-holiday', $htmlOne);
        self::assertStringContainsString('(libur)', $htmlOne);
        self::assertMatchesRegularExpression('/<th[^>]*title="[^"]*\(libur\)"[^>]*>\s*<div[^>]*>7<\/div>/', $htmlOne);
        self::assertDoesNotMatchRegularExpression('/<th[^>]*title="[^"]*\(libur\)"[^>]*>\s*<div[^>]*>8<\/div>/', $htmlOne);

        self::assertMatchesRegularExpression('/data-employee-id="5"[^>]*data-work-date="2026-12-07"[^>]*data-holiday="1"/', $htmlOne);
        self::assertMatchesRegularExpression('/data-employee-id="5"[^>]*data-work-date="2026-12-08"[^>]*data-holiday="0"/', $htmlOne);
        self::assertStringContainsString('sched-ind-present', $htmlOne);
        self::assertStringContainsString('sched-ind-late', $htmlOne);
        self::assertStringContainsString('sched-ind-early', $htmlOne);

        // Mode semua departemen: libur departemen 2 hanya berlaku untuk sel pegawai departemen 2.
        $allDept = $this->getWithSession('schedules?month=2026-12', 'hr');
        $htmlAll = (string) $allDept->getBody();
        self::assertMatchesRegularExpression('/data-employee-id="7"[^>]*data-work-date="2026-12-08"[^>]*data-holiday="1"/', $htmlAll);
        self::assertMatchesRegularExpression('/data-employee-id="5"[^>]*data-work-date="2026-12-08"[^>]*data-holiday="0"/', $htmlAll);
    }

    /**
     * Mengambil satu baris jadwal.
     *
     * @param int    $employeeId ID pegawai
     * @param string $workDate   tanggal kerja
     *
     * @return array<string, mixed>|null baris jadwal, atau null bila tidak ada
     */
    private function schedule(int $employeeId, string $workDate): ?array
    {
        $row = $this->db->table('schedules')
            ->where('employee_id', $employeeId)
            ->where('work_date', $workDate)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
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
