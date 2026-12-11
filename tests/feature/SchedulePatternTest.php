<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * Menguji CRUD pola jadwal, generator `source = pattern`, perlindungan jadwal
 * manual, idempotensi, dan command `schedule:generate` (T-015).
 *
 * Fixture memakai tanggal tetap Desember 2026 karena pola mingguan memerlukan
 * tanggal Senin yang stabil; pola rotasi diuji dengan siklus tiga hari.
 *
 * @internal
 */
final class SchedulePatternTest extends CIUnitTestCase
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

    /** Tanggal Senin untuk pola mingguan. */
    private const MONDAY = '2026-12-07';

    /**
     * Menyiapkan departemen, shift, dan pegawai.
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
                'code'               => 'SIANG',
                'name'               => 'Shift Siang',
                'start_time'         => '14:00:00',
                'end_time'           => '22:00:00',
                'is_overnight'       => 0,
                'break_start'        => null,
                'break_duration_min' => 0,
                'late_tolerance_min' => 0,
                'is_active'          => 1,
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
                'status'        => 'inactive',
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
        ]);
    }

    /**
     * Memastikan CRUD pola dan generate mingguan memakai indeks Senin = 0.
     */
    public function testWeeklyPatternCrudAndGeneration(): void
    {
        $days = [
            '0' => '1',
            '1' => '2',
            '2' => 'off',
            '3' => '1',
            '4' => '2',
            '5' => 'off',
            '6' => 'off',
        ];

        $create = $this->postWithCsrf(
            'schedules/patterns',
            $this->patternPayload(['days' => $days]),
            $this->authSession('hr'),
        );

        $create->assertRedirectTo('/schedules/patterns');
        $create->assertSessionHas('success');

        $pattern = $this->db->table('schedule_patterns')->get(1)->getRowArray();

        $this->assertNotNull($pattern);
        $this->assertSame(5, (int) $pattern['employee_id']);
        $this->assertSame(self::MONDAY, $pattern['effective_from']);
        $this->assertSame(7, (int) $pattern['cycle_days']);
        $this->assertSame(7, $this->db->table('schedule_pattern_days')
            ->where('pattern_id', (int) $pattern['id'])
            ->countAllResults());

        $list = $this->getWithSession('schedules/patterns', 'hr');

        $list->assertStatus(200);
        $list->assertSee('Andi Pratama');

        $edit = $this->getWithSession('schedules/patterns/' . (int) $pattern['id'] . '/edit', 'hr');

        $edit->assertStatus(200);
        $edit->assertSee('Komposisi hari');

        $generate = $this->postWithCsrf(
            'schedules/generate',
            ['month' => '2026-12', 'department_id' => '1'],
            $this->authSession('admin'),
        );

        $generate->assertRedirect();
        $generate->assertSessionHas('success');

        $this->assertSchedule(5, '2026-12-07', 1, 'pattern');
        $this->assertSchedule(5, '2026-12-08', 2, 'pattern');
        $this->assertSchedule(5, '2026-12-09', null, 'pattern');
        $this->assertSchedule(5, '2026-12-13', null, 'pattern');
        $this->assertSame(25, $this->db->table('schedules')
            ->where('employee_id', 5)
            ->countAllResults());
        $this->assertCount(25, $this->queuedRows());

        $again = $this->postWithCsrf(
            'schedules/generate',
            ['month' => '2026-12', 'department_id' => '1'],
            $this->authSession('admin'),
        );

        $again->assertRedirect();
        $this->assertCount(25, $this->queuedRows());
        $this->assertSame(25, $this->db->table('schedules')
            ->where('employee_id', 5)
            ->countAllResults());

        $updatedDays       = $days;
        $updatedDays['0']  = '2';

        $update = $this->postWithCsrf(
            'schedules/patterns/' . (int) $pattern['id'],
            $this->patternPayload(['days' => $updatedDays]),
            $this->authSession('hr'),
        );

        $update->assertRedirectTo('/schedules/patterns');

        $this->postWithCsrf(
            'schedules/generate',
            ['month' => '2026-12', 'department_id' => '1'],
            $this->authSession('admin'),
        )->assertRedirect();

        $this->assertSchedule(5, '2026-12-07', 2, 'pattern');
        $this->assertCount(25, $this->queuedRows());

        $delete = $this->postWithCsrf(
            'schedules/patterns/' . (int) $pattern['id'] . '/delete',
            [],
            $this->authSession('admin'),
        );

        $delete->assertRedirectTo('/schedules/patterns');
        $this->assertSame(0, $this->db->table('schedule_patterns')->countAllResults());
        $this->assertSame(0, $this->db->table('schedule_pattern_days')->countAllResults());
    }

    /**
     * Memastikan rotasi tiga hari berjalan dan jadwal manual/OFF tidak ditimpa.
     */
    public function testThreeDayRotationKeepsManualSchedules(): void
    {
        $days = ['0' => '1', '1' => '2', '2' => 'off'];

        $create = $this->postWithCsrf(
            'schedules/patterns',
            $this->patternPayload([
                'effective_from' => '2026-12-07',
                'effective_to'   => '2026-12-10',
                'cycle_days'     => '3',
                'days'           => $days,
            ]),
            $this->authSession('hr'),
        );

        $create->assertRedirectTo('/schedules/patterns');

        $this->db->table('schedules')->insertBatch([
            $this->scheduleRow(5, '2026-12-08', 1, 'manual'),
            $this->scheduleRow(5, '2026-12-09', null, 'manual'),
        ]);

        $generate = $this->postWithCsrf(
            'schedules/generate',
            ['month' => '2026-12', 'department_id' => '1'],
            $this->authSession('admin'),
        );

        $generate->assertRedirect();

        $this->assertSchedule(5, '2026-12-07', 1, 'pattern');
        $this->assertSchedule(5, '2026-12-08', 1, 'manual');
        $this->assertSchedule(5, '2026-12-09', null, 'manual');
        $this->assertSchedule(5, '2026-12-10', 1, 'pattern');

        $this->assertSame([
            '5|2026-12-07|schedule',
            '5|2026-12-10|schedule',
        ], $this->queuedRows());
    }

    /**
     * Memastikan validasi Senin, tumpang tindih, kelengkapan hari, dan shift.
     */
    public function testInvalidPatternsAreRejected(): void
    {
        $weekly = [
            '0' => '1',
            '1' => '1',
            '2' => '1',
            '3' => '1',
            '4' => '1',
            '5' => 'off',
            '6' => 'off',
        ];

        $notMonday = $this->postWithCsrf(
            'schedules/patterns',
            $this->patternPayload(['effective_from' => '2026-12-08', 'days' => $weekly]),
            $this->authSession('hr'),
        );

        $notMonday->assertRedirect();
        $notMonday->assertSessionHas('error');

        $base = $this->postWithCsrf(
            'schedules/patterns',
            $this->patternPayload([
                'effective_from' => '2026-12-07',
                'effective_to'   => '2026-12-20',
                'days'           => $weekly,
            ]),
            $this->authSession('hr'),
        );

        $base->assertRedirectTo('/schedules/patterns');

        $overlap = $this->postWithCsrf(
            'schedules/patterns',
            $this->patternPayload([
                'effective_from' => '2026-12-14',
                'effective_to'   => '2026-12-31',
                'days'           => $weekly,
            ]),
            $this->authSession('hr'),
        );

        $overlap->assertRedirect();
        $overlap->assertSessionHas('error');

        $missingDay       = $weekly;
        unset($missingDay['6']);

        $incomplete = $this->postWithCsrf(
            'schedules/patterns',
            $this->patternPayload([
                'employee_id'    => '7',
                'effective_from' => '2026-12-07',
                'effective_to'   => '',
                'days'           => $missingDay,
            ]),
            $this->authSession('hr'),
        );

        $incomplete->assertRedirect();
        $incomplete->assertSessionHas('error');

        $invalidShift              = $weekly;
        $invalidShift['3']         = '999';

        $invalid = $this->postWithCsrf(
            'schedules/patterns',
            $this->patternPayload([
                'employee_id'    => '7',
                'effective_from' => '2026-12-07',
                'effective_to'   => '',
                'days'           => $invalidShift,
            ]),
            $this->authSession('hr'),
        );

        $invalid->assertRedirect();
        $invalid->assertSessionHas('error');

        $this->assertSame(1, $this->db->table('schedule_patterns')->countAllResults());
        $this->assertSame(0, $this->db->table('schedules')->countAllResults());
    }

    /**
     * Memastikan halaman pola dan aksi generate hanya untuk admin/HR.
     */
    public function testPatternPagesAreRestrictedToAdminAndHr(): void
    {
        $this->get('schedules/patterns')->assertRedirectTo('/login');
        $this->getWithSession('schedules/patterns', 'supervisor', 1)->assertStatus(403);

        $hr = $this->getWithSession('schedules/patterns', 'hr');

        $hr->assertStatus(200);
        $hr->assertSee('Tambah pola');

        $this->postWithCsrf(
            'schedules/generate',
            ['month' => '2026-12', 'department_id' => ''],
            $this->authSession('supervisor', 1),
        )->assertStatus(403);
    }

    /**
     * Memastikan command `schedule:generate` memakai generator yang sama.
     */
    public function testCommandGeneratesFromPattern(): void
    {
        $patternId = $this->insertPattern(5, '2026-12-07', null, 7, [
            0 => 1,
            1 => 2,
            2 => null,
            3 => 1,
            4 => 2,
            5 => null,
            6 => null,
        ]);

        command('schedule:generate --month=2026-12 --pattern=' . $patternId);

        $this->assertSchedule(5, '2026-12-07', 1, 'pattern');
        $this->assertSchedule(5, '2026-12-08', 2, 'pattern');
        $this->assertSchedule(5, '2026-12-09', null, 'pattern');
        $this->assertSame(25, $this->db->table('schedules')
            ->where('employee_id', 5)
            ->countAllResults());
    }

    /**
     * Menyusun data form pola yang valid.
     *
     * @param array<string, mixed> $overrides nilai yang diganti
     *
     * @return array<string, mixed> data form lengkap
     */
    private function patternPayload(array $overrides = []): array
    {
        return array_merge([
            'employee_id'    => '5',
            'effective_from' => self::MONDAY,
            'effective_to'   => '',
            'cycle_days'     => '7',
            'days'           => [
                '0' => '1',
                '1' => '1',
                '2' => '1',
                '3' => '1',
                '4' => '1',
                '5' => 'off',
                '6' => 'off',
            ],
        ], $overrides);
    }

    /**
     * Menyisipkan pola dan komposisi harinya langsung ke database.
     *
     * @param int                 $employeeId ID pegawai
     * @param string              $from       tanggal mulai `Y-m-d`
     * @param string|null         $to         tanggal selesai `Y-m-d`, atau null
     * @param int                 $cycleDays  panjang siklus
     * @param array<int, int|null> $days      peta indeks hari ke ID shift
     *
     * @return int ID pola
     */
    private function insertPattern(
        int $employeeId,
        string $from,
        ?string $to,
        int $cycleDays,
        array $days,
    ): int {
        $this->db->table('schedule_patterns')->insert([
            'employee_id'    => $employeeId,
            'effective_from' => $from,
            'effective_to'   => $to,
            'cycle_days'     => $cycleDays,
            'created_at'     => self::NOW,
            'updated_at'     => null,
        ]);
        $patternId = (int) $this->db->insertID();

        $rows = [];

        foreach ($days as $index => $shiftId) {
            $rows[] = [
                'pattern_id' => $patternId,
                'day_index'  => $index,
                'shift_id'   => $shiftId,
                'created_at' => self::NOW,
                'updated_at' => null,
            ];
        }

        $this->db->table('schedule_pattern_days')->insertBatch($rows);

        return $patternId;
    }

    /**
     * Menyusun satu baris jadwal untuk fixture.
     *
     * @param int      $employeeId ID pegawai
     * @param string   $workDate   tanggal kerja
     * @param int|null $shiftId    ID shift, atau null untuk OFF
     * @param string   $source     sumber jadwal
     *
     * @return array<string, mixed> baris siap insert
     */
    private function scheduleRow(int $employeeId, string $workDate, ?int $shiftId, string $source): array
    {
        return [
            'employee_id'      => $employeeId,
            'work_date'        => $workDate,
            'shift_id'         => $shiftId,
            'override_holiday' => 0,
            'source'           => $source,
            'created_at'       => self::NOW,
            'updated_at'       => null,
        ];
    }

    /**
     * Memastikan satu jadwal memiliki shift dan sumber yang diharapkan.
     *
     * @param int      $employeeId ID pegawai
     * @param string   $workDate   tanggal kerja
     * @param int|null $shiftId    ID shift yang diharapkan, atau null untuk OFF
     * @param string   $source     sumber jadwal yang diharapkan
     */
    private function assertSchedule(int $employeeId, string $workDate, ?int $shiftId, string $source): void
    {
        $row = $this->db->table('schedules')
            ->where('employee_id', $employeeId)
            ->where('work_date', $workDate)
            ->get(1)
            ->getRowArray();

        $this->assertNotNull($row, 'Jadwal ' . $employeeId . ' pada ' . $workDate . ' harus ada.');
        $this->assertSame($shiftId, $row['shift_id'] === null ? null : (int) $row['shift_id']);
        $this->assertSame($source, $row['source']);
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
                'name'                 => 'Uji',
                'role'                 => $role,
                'department_id'        => $departmentId,
                'must_change_password' => false,
            ],
        ];
    }
}
