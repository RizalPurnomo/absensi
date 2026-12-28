<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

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
