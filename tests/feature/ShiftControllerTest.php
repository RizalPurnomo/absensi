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
use DateTimeImmutable;
use DateTimeZone;

/**
 * Menguji CRUD shift, validasi jam/istirahat, dan pemicu hitung ulang (T-012).
 *
 * Fixture jadwal memakai tanggal relatif terhadap hari ini agar aturan
 * "jadwal masa kini/depan" dapat diuji tanpa bergantung pada tanggal tetap.
 *
 * @internal
 */
final class ShiftControllerTest extends CIUnitTestCase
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

    /** Tanggal hari ini pada zona aplikasi. */
    private string $today;

    /** Tanggal besok pada zona aplikasi. */
    private string $tomorrow;

    /** Tanggal seminggu lalu pada zona aplikasi. */
    private string $pastDate;

    /**
     * Menyiapkan shift, pegawai, jadwal, dan baris kehadiran terkunci.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
        $this->today    = $today->format('Y-m-d');
        $this->tomorrow = $today->modify('+1 day')->format('Y-m-d');
        $this->pastDate = $today->modify('-7 days')->format('Y-m-d');

        $this->db->table('shifts')->insertBatch([
            [
                'id'                 => 1,
                'code'               => 'PAGI',
                'name'               => 'Shift Pagi',
                'start_time'         => '08:00:00',
                'end_time'           => '16:00:00',
                'is_overnight'       => 0,
                'break_start'        => '12:00:00',
                'break_duration_min' => 60,
                'late_tolerance_min' => 10,
                'color'              => '#0d6efd',
                'default_days'       => '1',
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
                'break_start'        => '02:00:00',
                'break_duration_min' => 30,
                'late_tolerance_min' => 0,
                'color'              => '#6610f2',
                'default_days'       => '67',
                'is_active'          => 1,
                'created_at'         => self::NOW,
            ],
            [
                'id'                 => 3,
                'code'               => 'CADANGAN',
                'name'               => 'Shift Cadangan',
                'start_time'         => '09:00:00',
                'end_time'           => '17:00:00',
                'is_overnight'       => 0,
                'break_start'        => null,
                'break_duration_min' => 0,
                'late_tolerance_min' => 0,
                'color'              => '#6c757d',
                'default_days'       => '12345',
                'is_active'          => 0,
                'created_at'         => self::NOW,
            ],
            [
                'id'                 => 4,
                'code'               => 'KEHADIRAN',
                'name'               => 'Shift Hanya Kehadiran',
                'start_time'         => '09:00:00',
                'end_time'           => '17:00:00',
                'is_overnight'       => 0,
                'break_start'        => null,
                'break_duration_min' => 0,
                'late_tolerance_min' => 0,
                'color'              => '#0d6efd',
                'default_days'       => '',
                'is_active'          => 1,
                'created_at'         => self::NOW,
            ],
            [
                'id'                 => 5,
                'code'               => 'POLA',
                'name'               => 'Shift Pola Jadwal',
                'start_time'         => '09:00:00',
                'end_time'           => '17:00:00',
                'is_overnight'       => 0,
                'break_start'        => null,
                'break_duration_min' => 0,
                'late_tolerance_min' => 0,
                'color'              => '#0d6efd',
                'default_days'       => '',
                'is_active'          => 1,
                'created_at'         => self::NOW,
            ],
        ]);

        $this->db->table('departments')->insert([
            'id'         => 1,
            'code'       => 'UMUM',
            'name'       => 'Umum',
            'created_at' => self::NOW,
        ]);

        $this->db->table('employees')->insertBatch([
            [
                'id'            => 5,
                'employee_no'   => 'E005',
                'pin'           => '1005',
                'name'          => 'Pegawai Lima',
                'department_id' => 1,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 6,
                'employee_no'   => 'E006',
                'pin'           => '1006',
                'name'          => 'Pegawai Enam',
                'department_id' => 1,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 7,
                'employee_no'   => 'E007',
                'pin'           => '1007',
                'name'          => 'Pegawai Tujuh',
                'department_id' => 1,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
            [
                'id'            => 8,
                'employee_no'   => 'E008',
                'pin'           => '1008',
                'name'          => 'Pegawai Delapan',
                'department_id' => 1,
                'status'        => 'active',
                'created_at'    => self::NOW,
            ],
        ]);

        $this->db->table('schedules')->insertBatch([
            [
                'employee_id'      => 5,
                'work_date'        => $this->today,
                'shift_id'         => 1,
                'override_holiday' => 0,
                'source'           => 'manual',
                'created_at'       => self::NOW,
            ],
            [
                'employee_id'      => 6,
                'work_date'        => $this->today,
                'shift_id'         => 1,
                'override_holiday' => 0,
                'source'           => 'manual',
                'created_at'       => self::NOW,
            ],
            [
                'employee_id'      => 6,
                'work_date'        => $this->tomorrow,
                'shift_id'         => 1,
                'override_holiday' => 0,
                'source'           => 'manual',
                'created_at'       => self::NOW,
            ],
            [
                'employee_id'      => 5,
                'work_date'        => $this->pastDate,
                'shift_id'         => 1,
                'override_holiday' => 0,
                'source'           => 'manual',
                'created_at'       => self::NOW,
            ],
            [
                'employee_id'      => 7,
                'work_date'        => $this->today,
                'shift_id'         => 2,
                'override_holiday' => 0,
                'source'           => 'manual',
                'created_at'       => self::NOW,
            ],
        ]);

        $this->db->table('attendance_daily')->insert([
            'employee_id'   => 6,
            'work_date'     => $this->today,
            'shift_id'      => 1,
            'status'        => 'HADIR',
            'is_locked'     => 1,
            'calculated_at' => self::NOW,
            'created_at'    => self::NOW,
        ]);

        $this->db->table('attendance_daily')->insert([
            'employee_id'   => 8,
            'work_date'     => $this->today,
            'shift_id'      => 4,
            'status'        => 'HADIR',
            'is_locked'     => 0,
            'calculated_at' => self::NOW,
            'created_at'    => self::NOW,
        ]);

        $this->db->table('schedule_patterns')->insert([
            'id'             => 1,
            'employee_id'    => 5,
            'effective_from' => $this->today,
            'cycle_days'     => 7,
            'created_at'     => self::NOW,
        ]);

        $this->db->table('schedule_pattern_days')->insert([
            'pattern_id' => 1,
            'day_index'  => 1,
            'shift_id'   => 5,
            'created_at' => self::NOW,
        ]);
    }

    /**
     * Memastikan tamu diarahkan ke halaman login.
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('shifts')->assertRedirectTo('/login');
    }

    /**
     * Memastikan hanya admin dan HR yang boleh mengakses master shift.
     */
    public function testOnlyAdminAndHrCanAccess(): void
    {
        $this->getWithSession('shifts', 'supervisor')->assertStatus(403);
        $this->getWithSession('shifts', 'admin')->assertStatus(200);
        $this->getWithSession('shifts', 'hr')->assertStatus(200);
    }

    /**
     * Memastikan daftar menampilkan shift, pencarian, filter status, dan
     * penanda lintas hari.
     */
    public function testIndexShowsShiftsWithFilters(): void
    {
        $result = $this->getWithSession('shifts', 'admin');

        $result->assertStatus(200);
        $result->assertSee('Shift Pagi');
        $result->assertSee('Shift Malam');
        $result->assertSee('Shift Cadangan');
        $result->assertSee('+1 hari');
        $result->assertSee('5 shift ditemukan');

        $searched = $this->getWithSession('shifts?q=Malam', 'admin');
        $searched->assertStatus(200);
        $searched->assertSee('Shift Malam');
        $searched->assertDontSee('Shift Pagi');

        $inactive = $this->getWithSession('shifts?status=inactive', 'hr');
        $inactive->assertStatus(200);
        $inactive->assertSee('Shift Cadangan');
        $inactive->assertDontSee('Shift Pagi');

        $active = $this->getWithSession('shifts?status=active', 'admin');
        $active->assertStatus(200);
        $active->assertSee('Shift Pagi');
        $active->assertDontSee('Shift Cadangan');
    }

    /**
     * Memastikan shift baru dengan istirahat di dalam rentang tersimpan.
     */
    public function testCreateShiftWithBreakInsideRange(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'code'        => 'SORE',
            'name'        => 'Shift Sore',
            'start_time'  => '14:00',
            'end_time'    => '22:00',
            'break_start' => '18:00',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('success');

        $row = $this->db->table('shifts')->where('code', 'SORE')->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('Shift Sore', $row['name']);
        self::assertSame('14:00:00', $row['start_time']);
        self::assertSame('18:00:00', $row['break_start']);
        self::assertSame(1, (int) $row['is_active']);
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan shift lintas hari menerima istirahat setelah tengah malam.
     */
    public function testCreateOvernightShiftWithBreakAfterMidnight(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'code'          => 'MALAM2',
            'name'          => 'Shift Malam Kedua',
            'start_time'    => '22:00',
            'end_time'      => '06:00',
            'is_overnight'  => '1',
            'break_start'   => '02:00',
            'break_duration_min' => '30',
        ]), $this->authSession('hr'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('success');

        $row = $this->db->table('shifts')->where('code', 'MALAM2')->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame(1, (int) $row['is_overnight']);
        self::assertSame('06:00:00', $row['end_time']);
    }

    /**
     * Memastikan kode shift duplikat ditolak tanpa menulis baris baru.
     */
    public function testCreateRejectsDuplicateCode(): void
    {
        $before = $this->db->table('shifts')->countAllResults();

        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'code' => 'PAGI',
            'name' => 'Pagi Ganda',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts/new');
        $result->assertSessionHas('error');
        self::assertSame($before, $this->db->table('shifts')->countAllResults());
    }

    /**
     * Memastikan jam pulang lebih kecil dari jam masuk ditolak bila bukan
     * shift lintas hari.
     */
    public function testCreateRejectsEarlierEndTimeWithoutOvernight(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'code'         => 'SALAH',
            'name'         => 'Shift Salah',
            'start_time'   => '22:00',
            'end_time'     => '06:00',
            'is_overnight' => '0',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('shifts')->where('code', 'SALAH')->countAllResults());
    }

    /**
     * Memastikan shift lintas hari dengan jam pulang lebih besar dari jam
     * masuk ditolak karena penandanya tidak konsisten.
     */
    public function testCreateRejectsOvernightWithLaterEndTime(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'code'         => 'SALAH2',
            'name'         => 'Shift Salah Dua',
            'start_time'   => '08:00',
            'end_time'     => '16:00',
            'is_overnight' => '1',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('shifts')->where('code', 'SALAH2')->countAllResults());
    }

    /**
     * Memastikan istirahat di luar rentang shift ditolak.
     */
    public function testCreateRejectsBreakOutsideShiftRange(): void
    {
        $before = $this->db->table('shifts')->countAllResults();

        $tooEarly = $this->postWithCsrf('shifts', $this->validPayload([
            'code'        => 'BREAK1',
            'name'        => 'Istirahat Terlalu Awal',
            'break_start' => '07:00',
        ]), $this->authSession('admin'));

        $tooEarly->assertRedirectTo('/shifts/new');
        $tooEarly->assertSessionHas('error');

        $tooLong = $this->postWithCsrf('shifts', $this->validPayload([
            'code'        => 'BREAK2',
            'name'        => 'Istirahat Terlalu Panjang',
            'break_start' => '15:30',
        ]), $this->authSession('admin'));

        $tooLong->assertRedirectTo('/shifts/new');
        $tooLong->assertSessionHas('error');
        self::assertSame($before, $this->db->table('shifts')->countAllResults());
    }

    /**
     * Memastikan istirahat tanpa jam mulai ditolak bila durasinya diisi.
     */
    public function testCreateRejectsBreakDurationWithoutStart(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'code'               => 'BREAK3',
            'name'               => 'Istirahat Tanpa Jam',
            'break_start'        => '',
            'break_duration_min' => '30',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('shifts')->where('code', 'BREAK3')->countAllResults());
    }

    /**
     * Memastikan jam yang tidak ada (25:00) ditolak service.
     */
    public function testCreateRejectsInvalidClockValue(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'code'       => 'JAM',
            'name'       => 'Jam Palsu',
            'start_time' => '25:00',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('shifts')->where('code', 'JAM')->countAllResults());
    }

    /**
     * Memastikan kode dengan karakter terlarang ditolak validasi server.
     */
    public function testCreateRejectsInvalidCodeCharacters(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'code' => 'PAGI SATU',
            'name' => 'Kode Dengan Spasi',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts/new');
        $result->assertSessionHas('errors');
        self::assertSame(0, $this->db->table('shifts')->where('name', 'Kode Dengan Spasi')->countAllResults());
    }

    /**
     * Memastikan perubahan shift meng-enqueue jadwal masa kini/depan yang
     * memakai shift, melewati tanggal lampau dan baris terkunci.
     */
    public function testUpdateEnqueuesCurrentAndFutureSchedules(): void
    {
        $result = $this->postWithCsrf('shifts/1', $this->validPayload([
            'code'       => 'PAGI',
            'name'       => 'Shift Pagi Diperbarui',
            'start_time' => '07:00',
            'end_time'   => '15:00',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('success');

        $row = $this->db->table('shifts')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('Shift Pagi Diperbarui', $row['name']);
        self::assertSame('07:00:00', $row['start_time']);

        $expected = [
            '5|' . $this->today . '|shift',
            '6|' . $this->tomorrow . '|shift',
        ];
        self::assertSame($expected, $this->queuedRows());
    }

    /**
     * Memastikan menonaktifkan shift juga meng-enqueue jadwal terdampak.
     */
    public function testDeactivateShiftEnqueuesAffectedSchedules(): void
    {
        $result = $this->postWithCsrf('shifts/1/deactivate', [], $this->authSession('hr'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('success');

        $row = $this->db->table('shifts')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame(0, (int) $row['is_active']);

        $expected = [
            '5|' . $this->today . '|shift',
            '6|' . $this->tomorrow . '|shift',
        ];
        self::assertSame($expected, $this->queuedRows());

        $activate = $this->postWithCsrf('shifts/1/activate', [], $this->authSession('hr'));
        $activate->assertRedirectTo('/shifts');
        $activate->assertSessionHas('success');

        $row = $this->db->table('shifts')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame(1, (int) $row['is_active']);
        self::assertSame($expected, $this->queuedRows());
    }

    /**
     * Memastikan shift yang dipakai jadwal tidak dapat dihapus.
     */
    public function testDeleteRejectsUsedShift(): void
    {
        $result = $this->postWithCsrf('shifts/1/delete', [], $this->authSession('admin'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('error');
        self::assertSame(1, $this->db->table('shifts')->where('id', 1)->countAllResults());
    }

    /**
     * Memastikan shift yang hanya dipakai baris kehadiran juga tidak dapat
     * dihapus.
     */
    public function testDeleteRejectsShiftUsedByAttendanceOnly(): void
    {
        $result = $this->postWithCsrf('shifts/4/delete', [], $this->authSession('admin'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('error');
        self::assertSame(1, $this->db->table('shifts')->where('id', 4)->countAllResults());
    }

    /**
     * Memastikan shift yang dipakai pola jadwal juga tidak dapat dihapus.
     */
    public function testDeleteRejectsShiftUsedBySchedulePattern(): void
    {
        $result = $this->postWithCsrf('shifts/5/delete', [], $this->authSession('admin'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('error');
        self::assertSame(1, $this->db->table('shifts')->where('id', 5)->countAllResults());
    }

    /**
     * Memastikan shift yang belum dipakai dapat dihapus.
     */
    public function testDeleteRemovesUnusedShift(): void
    {
        $result = $this->postWithCsrf('shifts/3/delete', [], $this->authSession('admin'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('success');
        self::assertSame(0, $this->db->table('shifts')->where('id', 3)->countAllResults());
    }

    /**
     * Memastikan halaman ubah shift yang tidak ada menghasilkan 404.
     */
    public function testEditingUnknownShiftReturnsNotFound(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->getWithSession('shifts/999/edit', 'admin');
    }

    /**
     * Memastikan penghapusan shift yang tidak ada menghasilkan 404.
     */
    public function testDeletingUnknownShiftReturnsNotFound(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->postWithCsrf('shifts/999/delete', [], $this->authSession('admin'));
    }

    /**
     * Memastikan form tambah menampilkan warna dan pilihan hari default.
     */
    public function testFormShowsColorPickerAndDefaultDayCheckboxes(): void
    {
        $result = $this->getWithSession('shifts/1/edit', 'admin');

        $result->assertStatus(200);
        $result->assertSee('name="color"');
        $result->assertSee('value="#0d6efd"');
        $result->assertSee('name="default_days[]"');
        $result->assertSee('Sen');
        $result->assertSee('Min');
    }

    /**
     * Memastikan daftar menampilkan swatch warna dan label hari default.
     */
    public function testIndexShowsColorAndDefaultDays(): void
    {
        $result = $this->getWithSession('shifts', 'admin');

        $result->assertStatus(200);
        $result->assertSee('Warna');
        $result->assertSee('Hari default');
        $result->assertSee('#0d6efd');
        $result->assertSee('Sen');
        $result->assertSee('Sab, Min');
    }

    /**
     * Memastikan warna dan hari default tersimpan terurut serta tampil di form.
     */
    public function testCreateStoresColorAndDefaultDays(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'code'         => 'SORE',
            'name'         => 'Shift Sore',
            'start_time'   => '14:00',
            'end_time'     => '22:00',
            'break_start'  => '18:00',
            'is_active'    => '0',
            'color'        => '#FF5733',
            'default_days' => ['5', '3', '4', '3'],
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('success');

        $row = $this->db->table('shifts')->where('code', 'SORE')->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('#ff5733', $row['color']);
        self::assertSame('345', $row['default_days']);

        $form = $this->getWithSession('shifts/' . $row['id'] . '/edit', 'admin');
        $form->assertSee('value="#ff5733"');
    }

    /**
     * Memastikan warna kosong mendapat warna bawaan dan hari default boleh kosong.
     */
    public function testCreateUsesDefaultColorWhenEmpty(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'color'        => '',
            'default_days' => [],
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('success');

        $row = $this->db->table('shifts')->where('code', 'BARU')->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('#0d6efd', $row['color']);
        self::assertSame('', $row['default_days']);
    }

    /**
     * Memastikan format warna selain #RRGGBB ditolak.
     */
    public function testCreateRejectsInvalidColor(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'color' => 'merah',
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('shifts')->where('code', 'BARU')->countAllResults());
    }

    /**
     * Memastikan nomor hari di luar 1–7 ditolak.
     */
    public function testCreateRejectsInvalidDefaultDay(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'default_days' => ['8'],
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('shifts')->where('code', 'BARU')->countAllResults());
    }

    /**
     * Memastikan hari default yang sudah dipakai shift aktif lain ditolak.
     */
    public function testCreateRejectsDuplicateDefaultDayWithActiveShift(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'default_days' => ['1'],
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts/new');
        $result->assertSessionHas('error');
        self::assertSame(0, $this->db->table('shifts')->where('code', 'BARU')->countAllResults());
    }

    /**
     * Memastikan shift nonaktif tidak menghalangi hari default shift aktif baru.
     */
    public function testCreateAllowsDefaultDayUsedByInactiveShift(): void
    {
        $result = $this->postWithCsrf('shifts', $this->validPayload([
            'code'         => 'SORE',
            'name'         => 'Shift Sore',
            'start_time'   => '14:00',
            'end_time'     => '22:00',
            'break_start'  => '18:00',
            'default_days' => ['3'],
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('success');

        $row = $this->db->table('shifts')->where('code', 'SORE')->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('3', $row['default_days']);
    }

    /**
     * Memastikan perubahan hari default yang bentrok dengan shift aktif ditolak.
     */
    public function testUpdateRejectsDuplicateDefaultDay(): void
    {
        $result = $this->postWithCsrf('shifts/2', $this->validPayload([
            'code'         => 'MALAM',
            'name'         => 'Shift Malam',
            'start_time'   => '22:00',
            'end_time'     => '06:00',
            'is_overnight' => '1',
            'break_start'  => '02:00',
            'break_duration_min' => '30',
            'default_days' => ['1', '6'],
        ]), $this->authSession('admin'));

        $result->assertRedirectTo('/shifts/2/edit');
        $result->assertSessionHas('error');
        self::assertSame('67', $this->db->table('shifts')->where('id', 2)->get()->getRowArray()['default_days']);
    }

    /**
     * Memastikan mengaktifkan shift dengan hari default bentrok ditolak.
     */
    public function testActivateRejectsDefaultDayConflict(): void
    {
        $result = $this->postWithCsrf('shifts/3/activate', [], $this->authSession('admin'));

        $result->assertRedirectTo('/shifts');
        $result->assertSessionHas('error');
        self::assertSame(0, (int) $this->db->table('shifts')->where('id', 3)->get()->getRowArray()['is_active']);
    }

    /**
     * Memastikan warna dan hari default ikut tercatat di audit log.
     */
    public function testColorAndDefaultDaysAreAudited(): void
    {
        $this->postWithCsrf('shifts', $this->validPayload([
            'color'        => '#198754',
            'default_days' => ['3'],
        ]), $this->authSession('admin'));

        $row = $this->auditRow('shifts_create');
        self::assertIsArray($row);
        $newValues = json_decode((string) $row['new_values'], true);
        self::assertSame('#198754', $newValues['color'] ?? null);
        self::assertSame('3', $newValues['default_days'] ?? null);
    }

    /**
     * Menyusun data form shift yang valid dengan nilai bawaan.
     *
     * @param array<string, mixed> $overrides nilai yang diganti
     *
     * @return array<string, mixed> data form lengkap
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'code'                      => 'BARU',
            'name'                      => 'Shift Baru',
            'start_time'                => '08:00',
            'end_time'                  => '16:00',
            'is_overnight'              => '0',
            'checkin_open_before_min'   => '180',
            'checkout_close_after_min'  => '360',
            'late_tolerance_min'        => '10',
            'early_leave_tolerance_min' => '0',
            'break_start'               => '12:00',
            'break_duration_min'        => '60',
            'min_work_min'              => '0',
            'overtime_min_min'          => '30',
            'overtime_step_min'         => '30',
            'is_active'                 => '1',
        ], $overrides);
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
     * Mengambil satu baris audit log berdasarkan aksi.
     *
     * @param string $action nama aksi audit
     *
     * @return array<string, mixed>|null baris audit terakhir, atau null
     */
    private function auditRow(string $action): ?array
    {
        $row = $this->db->table('audit_logs')
            ->where('action', $action)
            ->orderBy('id', 'DESC')
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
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
