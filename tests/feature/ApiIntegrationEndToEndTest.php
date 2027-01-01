<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\ApiClientRepository;
use App\Services\ApiAuthService;
use App\Services\CalculationService;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use CodeIgniter\Test\Mock\MockInputOutput;
use Config\Services;
use DateTimeImmutable;

/**
 * Menguji alur integrasi penuh aplikasi kepegawaian dan ecuti (T-046).
 *
 * Rantai yang diuji: provisioning kredensial lewat `api:create-client`,
 * autentikasi Bearer/scope, pembacaan master/Attendance Report/Raw Data,
 * pengiriman/perubahan/pembatalan cuti, pemrosesan antrian kalkulasi, lalu
 * pembacaan ulang laporan oleh kepegawaian tanpa mengubah tap maupun baris
 * `attendance_daily` terkunci.
 *
 * @internal
 */
final class ApiIntegrationEndToEndTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Waktu acuan pembuatan data uji. */
    private const NOW = '2026-12-20 09:00:00';

    /** Waktu acuan pemrosesan antrian kalkulasi. */
    private const CALC_NOW = '2026-12-24 09:00:00';

    /** ID pegawai uji. */
    private const EMPLOYEE_ID = 1;

    /** ID device uji. */
    private const DEVICE_ID = 1;

    /** ID shift pagi uji. */
    private const SHIFT_ID = 1;

    /** Penanggap keluaran CLI saat provisioning klien. */
    private MockInputOutput $io;

    /** Token mentah klien kepegawaian hasil provisioning. */
    private string $readToken;

    /** Token mentah klien ecuti hasil provisioning. */
    private string $leavesToken;

    /**
     * Menyiapkan kredensial, master, jadwal, tap, dan hasil kalkulasi dasar.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Services::injectMock('cache', new MockCache());
        Services::injectMock('apiAuthService', new ApiAuthService(new ApiClientRepository($this->db), Services::cache()));
        $this->io = new MockInputOutput();
        CLI::setInputOutput($this->io);

        $this->readToken   = $this->provisionClient('kepegawaian', 'Aplikasi Kepegawaian', 'attendance:read');
        $this->leavesToken = $this->provisionClient('ecuti', 'Aplikasi Ecuti', 'leaves:write');

        $this->seedMasterData();
        $this->seedAttendanceSource();

        $this->calculation()->enqueueMany([
            ['employee_id' => self::EMPLOYEE_ID, 'work_date' => '2026-12-21'],
            ['employee_id' => self::EMPLOYEE_ID, 'work_date' => '2026-12-22'],
            ['employee_id' => self::EMPLOYEE_ID, 'work_date' => '2026-12-23'],
        ], CalculationService::REASON_SCHEDULE, $this->calcNow());
        $this->drainQueue();
    }

    /**
     * Mengembalikan IO CLI bawaan setelah tiap pengujian.
     */
    protected function tearDown(): void
    {
        CLI::resetInputOutput();

        parent::tearDown();
    }

    /**
     * Alur penuh: baca data kepegawaian, cuti ecuti, kalkulasi ulang, lalu batal.
     */
    public function testFullKepegawaianAndEcutiLifecycle(): void
    {
        self::assertSame('kepegawaian', $this->getJson('api/v1/me', $this->readToken)['json']['data']['client_code']);
        self::assertSame('ecuti', $this->getJson('api/v1/me', $this->leavesToken)['json']['data']['client_code']);

        $employees = $this->getJson('api/v1/employees?employee_ids[]=1', $this->readToken);
        self::assertSame(200, $employees['status']);
        self::assertSame('E001', $employees['json']['data'][0]['employee_no']);

        $reportPath = 'api/v1/attendance/report?start_date=2026-12-21&end_date=2026-12-23';
        $baseline   = $this->getJson($reportPath, $this->readToken);
        self::assertSame(['HADIR', 'HADIR', 'HADIR'], array_column($baseline['json']['data'], 'status'));

        $rawPath    = 'api/v1/raw-data?start_date=2026-12-21&end_date=2026-12-23&pins[]=1001';
        $rawInitial = $this->getJson($rawPath, $this->readToken);
        self::assertSame(6, $rawInitial['json']['meta']['total']);

        $lockedBefore = $this->lockedRow();

        $created = $this->postJson('api/v1/leaves', $this->leavePayload('2026-12-21', '2026-12-22'), $this->leavesToken);
        self::assertSame(201, $created['status']);
        self::assertSame('approved', $created['json']['data']['status']);
        self::assertSame('ecuti', $created['json']['data']['source']);

        $this->drainQueue();
        $withLeave = $this->getJson($reportPath, $this->readToken);
        self::assertSame(['EXCEPTION', 'EXCEPTION', 'HADIR'], array_column($withLeave['json']['data'], 'status'));
        self::assertSame(['Cuti', 'Cuti', ''], array_column($withLeave['json']['data'], 'description'));
        self::assertSame('CUTI', $withLeave['json']['data'][0]['exception_type_code']);

        $updated = $this->postJson('api/v1/leaves', $this->leavePayload('2026-12-22', '2026-12-22'), $this->leavesToken);
        self::assertSame(200, $updated['status']);
        self::assertSame($created['json']['data']['id'], $updated['json']['data']['id']);
        $this->drainQueue();
        $afterUpdate = $this->getJson($reportPath, $this->readToken);
        self::assertSame(['HADIR', 'EXCEPTION', 'HADIR'], array_column($afterUpdate['json']['data'], 'status'));

        $cancel = $this->postJson('api/v1/leaves/cancel', ['external_id' => 'ECUTI-E2E-001'], $this->leavesToken);
        self::assertSame(200, $cancel['status']);
        self::assertSame('rejected', $cancel['json']['data']['status']);
        $this->drainQueue();

        $afterCancel = $this->getJson($reportPath, $this->readToken);
        self::assertSame(['HADIR', 'HADIR', 'HADIR'], array_column($afterCancel['json']['data'], 'status'));
        self::assertSame($rawInitial['json']['data'], $this->getJson($rawPath, $this->readToken)['json']['data']);
        self::assertSame($lockedBefore, $this->lockedRow());
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
        self::assertGreaterThanOrEqual(4, $this->db->table('calculation_runs')->countAllResults());
    }

    /**
     * Scope klien memisahkan akses baca kepegawaian dan akses tulis ecuti.
     */
    public function testClientScopesKeepReadAndWriteSeparated(): void
    {
        $leave = $this->postJson('api/v1/leaves', $this->leavePayload('2026-12-21', '2026-12-22'), $this->readToken);
        self::assertSame(403, $leave['status']);
        self::assertSame('INSUFFICIENT_SCOPE', $leave['json']['error']['code']);

        $cancel = $this->postJson('api/v1/leaves/cancel', ['external_id' => 'ECUTI-E2E-001'], $this->readToken);
        self::assertSame(403, $cancel['status']);
        self::assertSame('INSUFFICIENT_SCOPE', $cancel['json']['error']['code']);

        foreach (['api/v1/employees', 'api/v1/attendance/report?start_date=2026-12-21&end_date=2026-12-23', 'api/v1/raw-data?start_date=2026-12-21&end_date=2026-12-23'] as $path) {
            $read = $this->getJson($path, $this->leavesToken);
            self::assertSame(403, $read['status'], $path);
            self::assertSame('INSUFFICIENT_SCOPE', $read['json']['error']['code'], $path);
        }

        self::assertSame(0, $this->db->table('employee_exceptions')->countAllResults());
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Menyiapkan departemen, pegawai, shift, jenis exception, dan device uji.
     */
    private function seedMasterData(): void
    {
        $this->db->table('departments')->insert([
            'id'         => 1,
            'code'       => 'OPS',
            'name'       => 'Operasional',
            'created_at' => self::NOW,
        ]);

        $this->db->table('employees')->insert([
            'id'            => self::EMPLOYEE_ID,
            'employee_no'   => 'E001',
            'pin'           => '1001',
            'nik'           => '3175000000000001',
            'name'          => 'Andi Pratama',
            'department_id' => 1,
            'position'      => 'Staf',
            'join_date'     => '2024-01-01',
            'resign_date'   => null,
            'status'        => 'active',
            'created_at'    => self::NOW,
        ]);

        $this->db->table('shifts')->insert([
            'id'                        => self::SHIFT_ID,
            'code'                      => 'PAGI',
            'name'                      => 'Shift Pagi',
            'start_time'                => '08:00:00',
            'end_time'                  => '16:00:00',
            'is_overnight'              => 0,
            'checkin_open_before_min'   => 180,
            'checkout_close_after_min'  => 360,
            'late_tolerance_min'        => 10,
            'early_leave_tolerance_min' => 0,
            'break_start'               => '12:00:00',
            'break_duration_min'        => 60,
            'min_work_min'              => 0,
            'overtime_min_min'          => 30,
            'overtime_step_min'         => 30,
            'is_active'                 => 1,
            'created_at'                => self::NOW,
        ]);

        $this->db->table('exception_types')->insert([
            'id'                  => 1,
            'code'                => 'CUTI',
            'name'                => 'Cuti',
            'counts_as_present'   => 1,
            'is_paid'             => 1,
            'requires_attachment' => 0,
            'is_active'           => 1,
            'created_at'          => self::NOW,
        ]);

        $this->db->table('devices')->insert([
            'id'            => self::DEVICE_ID,
            'serial_number' => 'SN001',
            'name'          => 'Mesin Depan',
            'timezone'      => 'Asia/Jakarta',
            'status'        => 'active',
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Menyiapkan jadwal, tap mentah, dan satu baris kehadiran terkunci uji.
     */
    private function seedAttendanceSource(): void
    {
        foreach (['2026-12-21', '2026-12-22', '2026-12-23'] as $date) {
            $this->db->table('schedules')->insert([
                'employee_id'      => self::EMPLOYEE_ID,
                'work_date'        => $date,
                'shift_id'         => self::SHIFT_ID,
                'override_holiday' => 0,
                'source'           => 'manual',
                'created_at'       => self::NOW,
            ]);

            foreach (['07:55:00', '16:05:00'] as $time) {
                $punchTime = $date . ' ' . $time;
                $this->db->table('raw_logs')->insert([
                    'device_id'   => self::DEVICE_ID,
                    'pin'         => '1001',
                    'punch_time'  => $punchTime,
                    'raw_line'    => $punchTime,
                    'employee_id' => self::EMPLOYEE_ID,
                    'received_at' => self::NOW,
                ]);
            }
        }

        $this->db->table('attendance_daily')->insert([
            'employee_id'       => self::EMPLOYEE_ID,
            'work_date'         => '2026-12-23',
            'shift_id'          => self::SHIFT_ID,
            'shift_start'       => '2026-12-23 08:00:00',
            'shift_end'         => '2026-12-23 16:00:00',
            'first_in'          => '2026-12-23 07:55:00',
            'last_out'          => '2026-12-23 16:05:00',
            'punch_count'       => 2,
            'status'            => 'HADIR',
            'late_minutes'      => 0,
            'early_leave_minutes' => 0,
            'work_minutes'      => 420,
            'overtime_minutes'  => 0,
            'is_manual_override' => 0,
            'is_locked'         => 1,
            'calculated_at'     => self::NOW,
            'created_at'        => self::NOW,
        ]);
    }

    /**
     * Membuat kredensial API lewat command dan mengambil token sekali tampil.
     *
     * @param string $code  kode klien
     * @param string $name  nama tampilan klien
     * @param string $scope scope tunggal klien
     *
     * @return string token mentah hasil provisioning
     */
    private function provisionClient(string $code, string $name, string $scope): string
    {
        command('api:create-client ' . escapeshellarg($code) . ' ' . escapeshellarg($name) . ' ' . $scope);
        $output = str_replace("\r\n", "\n", (string) preg_replace('/\e\[[0-9;]*m/', '', $this->io->getOutput()));

        if (preg_match_all('/^Token API \(tampil sekali\): ([a-f0-9]{64})$/m', $output, $matches) < 1) {
            self::fail('Token provisioning tidak ditemukan untuk klien ' . $code . '.');
        }

        return $matches[1][array_key_last($matches[1])];
    }

    /**
     * Mengirim permintaan GET dengan header Bearer dan membaca hasilnya.
     *
     * @param string $path  path dan query string endpoint
     * @param string $token token mentah klien
     *
     * @return array{status: int, json: array<string, mixed>} kode status dan isi JSON
     */
    private function getJson(string $path, string $token): array
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->get($path)
            ->response();
        $status = $response->getStatusCode();

        return ['status' => $status, 'json' => json_decode($response->getBody(), true)];
    }

    /**
     * Mengirim permintaan POST JSON dengan header Bearer dan membaca hasilnya.
     *
     * @param string               $path    path endpoint
     * @param array<string, mixed> $payload isi body
     * @param string               $token   token mentah klien
     *
     * @return array{status: int, json: array<string, mixed>} kode status dan isi JSON
     */
    private function postJson(string $path, array $payload, string $token): array
    {
        $response = $this->withBodyFormat('json')
            ->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->post($path, $payload)
            ->response();
        $status = $response->getStatusCode();

        return ['status' => $status, 'json' => json_decode($response->getBody(), true)];
    }

    /**
     * Menyusun payload cuti ecuti untuk satu kisaran tanggal.
     *
     * @param string $startDate tanggal mulai `Y-m-d`
     * @param string $endDate   tanggal selesai `Y-m-d`
     *
     * @return array<string, string> payload permintaan
     */
    private function leavePayload(string $startDate, string $endDate): array
    {
        return [
            'external_id' => 'ECUTI-E2E-001',
            'employee_no' => 'E001',
            'start_date'  => $startDate,
            'end_date'    => $endDate,
            'reason'      => 'Cuti tahunan',
        ];
    }

    /**
     * Membuat waktu acuan tetap untuk pemrosesan antrian.
     *
     * @return DateTimeImmutable waktu kalkulasi
     */
    private function calcNow(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::CALC_NOW);
    }

    /**
     * Mengambil service kalkulasi terdaftar.
     *
     * @return CalculationService service kalkulasi
     */
    private function calculation(): CalculationService
    {
        return Services::calculationService(false);
    }

    /**
     * Menghabiskan seluruh antrian kalkulasi dalam beberapa batch.
     */
    private function drainQueue(): void
    {
        for ($batch = 0; $batch < 5; $batch++) {
            $result = $this->calculation()->processBatch(100, $this->calcNow());

            if ($result->processed === 0) {
                return;
            }
        }

        self::fail('Antrian kalkulasi tidak habis setelah lima batch.');
    }

    /**
     * Mengambil baris `attendance_daily` terkunci untuk jaminan tidak ditimpa.
     *
     * @return array<string, mixed>|null baris terkunci
     */
    private function lockedRow(): ?array
    {
        $row = $this->db->table('attendance_daily')
            ->where('employee_id', self::EMPLOYEE_ID)
            ->where('work_date', '2026-12-23')
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }
}
