<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\ApiClientRepository;
use App\Services\ApiAuthService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use Config\Services;

/**
 * Menguji endpoint baca API untuk aplikasi kepegawaian (T-044).
 *
 * Meliputi master pegawai, Attendance Report, Raw Data, scope, paginasi,
 * validasi 422, serta jaminan tidak ada penulisan pada data yang dibaca.
 *
 * @internal
 */
final class ApiReadEndpointsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Token klien dengan scope baca. */
    private const TOKEN_READ = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** Token klien dengan scope tulis cuti saja. */
    private const TOKEN_LEAVES = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** Waktu acuan data uji. */
    private const NOW = '2026-12-15 12:00:00';

    /**
     * Menyiapkan klien API, master, tap mentah, dan kehadiran uji.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Services::injectMock('cache', new MockCache());
        Services::injectMock('apiAuthService', new ApiAuthService(new ApiClientRepository($this->db), Services::cache()));

        $this->db->table('api_clients')->insertBatch([
            $this->clientRow(1, 'kepegawaian', 'Kepegawaian', self::TOKEN_READ, 'attendance:read'),
            $this->clientRow(2, 'ecuti', 'Ecuti', self::TOKEN_LEAVES, 'leaves:write'),
        ]);

        $this->db->table('departments')->insertBatch([
            $this->departmentRow(1, 'OPS', 'Operasional'),
            $this->departmentRow(2, 'GDG', 'Gudang'),
        ]);

        $this->db->table('employees')->insertBatch([
            $this->employeeRow(1, 'E001', '1001', 'Andi Pratama', 1, 'active'),
            $this->employeeRow(2, 'E002', '1002', 'Budi Santoso', 2, 'inactive'),
            $this->employeeRow(3, 'E003', '1003', 'Cici Lestari', 1, 'active'),
        ]);

        $this->db->table('shifts')->insert([
            'id'         => 1,
            'code'       => 'PAGI',
            'name'       => 'Shift Pagi',
            'start_time' => '08:00:00',
            'end_time'   => '16:00:00',
            'created_at' => self::NOW,
        ]);

        $this->db->table('exception_types')->insert([
            'id'         => 1,
            'code'       => 'SAKIT',
            'name'       => 'Sakit',
            'created_at' => self::NOW,
        ]);

        $this->db->table('holidays')->insert([
            'id'           => 1,
            'holiday_date' => '2026-12-25',
            'name'         => 'Natal',
            'type'         => 'national',
            'created_at'   => self::NOW,
        ]);

        $this->db->table('devices')->insert([
            'id'                 => 1,
            'serial_number'      => 'SN001',
            'name'               => 'Mesin Depan',
            'location'           => null,
            'ip_address'         => null,
            'timezone'           => 'Asia/Jakarta',
            'firmware'           => null,
            'push_version'       => null,
            'last_seen_at'       => null,
            'last_attlog_stamp'  => null,
            'last_operlog_stamp' => null,
            'status'             => 'active',
            'created_at'         => self::NOW,
            'updated_at'         => null,
        ]);

        $this->db->table('device_users')->insert([
            'device_id'  => 1,
            'pin'        => '9999',
            'name'       => 'User Mesin',
            'privilege'  => 0,
            'created_at' => self::NOW,
        ]);

        $this->db->table('raw_logs')->insertBatch([
            $this->rawLogRow(1, '1001', '2026-12-01 08:04:00', 1),
            $this->rawLogRow(2, '1001', '2026-12-01 16:02:00', 1),
            $this->rawLogRow(3, '9999', '2026-12-01 09:00:00', null),
        ]);

        $this->db->table('attendance_daily')->insertBatch([
            $this->attendanceRow(1, 1, '2026-12-01', 'HADIR', 25, 10, 395, 60),
            $this->attendanceRow(2, 3, '2026-12-01', 'HADIR', 0, 0, 480, 0),
            $this->attendanceRow(3, 1, '2026-12-02', 'EXCEPTION', 0, 0, 0, 0, 1),
            $this->attendanceRow(4, 2, '2026-12-25', 'LIBUR', 0, 0, 0, 0),
        ]);
    }

    /**
     * Endpoint baca menolak klien tanpa scope `attendance:read`.
     */
    public function testReadEndpointsRequireAttendanceReadScope(): void
    {
        foreach (['api/v1/employees', 'api/v1/attendance/report', 'api/v1/raw-data'] as $path) {
            $response = $this->withHeaders($this->bearer(self::TOKEN_LEAVES))->get($path)->response();

            self::assertSame(403, $response->getStatusCode(), $path);
            self::assertSame('INSUFFICIENT_SCOPE', $this->errorCode($response->getBody()));
        }
    }

    /**
     * Master pegawai mengembalikan field yang disepakati, filter, dan paginasi.
     */
    public function testEmployeesEndpointFiltersAndPaginates(): void
    {
        $response = $this->withHeaders($this->bearer(self::TOKEN_READ))
            ->get('api/v1/employees?status=active&department_id=1&employee_ids[]=1&employee_ids[]=3&per_page=1')
            ->response();

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        self::assertSame(2, $payload['meta']['total']);
        self::assertSame(1, $payload['meta']['page']);
        self::assertSame(1, $payload['meta']['per_page']);
        self::assertSame(2, $payload['meta']['total_pages']);
        self::assertCount(1, $payload['data']);
        self::assertSame([
            'id',
            'employee_no',
            'pin',
            'nik',
            'name',
            'department_id',
            'department_code',
            'department_name',
            'position',
            'join_date',
            'resign_date',
            'status',
        ], array_keys($payload['data'][0]));
        self::assertSame('E001', $payload['data'][0]['employee_no']);
        self::assertSame('OPS', $payload['data'][0]['department_code']);

        $inactive = $this->jsonPayload('api/v1/employees?status=inactive');
        self::assertSame(1, $inactive['meta']['total']);
        self::assertSame('E002', $inactive['data'][0]['employee_no']);
    }

    /**
     * Attendance Report mengikuti nilai laporan web, keterangan turunan, dan filter.
     */
    public function testAttendanceReportMatchesWebValuesAndFilters(): void
    {
        $payload = $this->jsonPayload('api/v1/attendance/report?start_date=2026-12-01&end_date=2026-12-02&per_page=10');

        self::assertSame(3, $payload['meta']['total']);
        self::assertSame('2026-12-01', $payload['data'][0]['work_date']);
        self::assertSame('E001', $payload['data'][0]['employee_no']);
        self::assertSame('Andi Pratama', $payload['data'][0]['name']);
        self::assertSame('OPS', $payload['data'][0]['department_code']);
        self::assertSame('PAGI', $payload['data'][0]['shift_code']);
        self::assertSame('2026-12-01 08:00:00', $payload['data'][0]['shift_start']);
        self::assertSame('2026-12-01 16:00:00', $payload['data'][0]['shift_end']);
        self::assertSame('2026-12-01 08:25:00', $payload['data'][0]['first_in']);
        self::assertSame('2026-12-01 15:50:00', $payload['data'][0]['last_out']);
        self::assertSame(2, $payload['data'][0]['punch_count']);
        self::assertSame('HADIR', $payload['data'][0]['status']);
        self::assertSame('Terlambat 25 mnt; Pulang cepat 10 mnt', $payload['data'][0]['description']);
        self::assertSame(25, $payload['data'][0]['late_minutes']);
        self::assertSame(10, $payload['data'][0]['early_leave_minutes']);
        self::assertSame(395, $payload['data'][0]['work_minutes']);
        self::assertSame(60, $payload['data'][0]['overtime_minutes']);
        self::assertSame(0, $payload['data'][0]['is_manual_override']);
        self::assertSame(0, $payload['data'][0]['is_locked']);

        $exception = $this->jsonPayload('api/v1/attendance/report?start_date=2026-12-01&end_date=2026-12-02&status=EXCEPTION');
        self::assertSame(1, $exception['meta']['total']);
        self::assertSame('Sakit', $exception['data'][0]['description']);
        self::assertSame('SAKIT', $exception['data'][0]['exception_type_code']);

        $byDept = $this->jsonPayload('api/v1/attendance/report?start_date=2026-12-01&end_date=2026-12-25&department_id=2');
        self::assertSame(1, $byDept['meta']['total']);
        self::assertSame('E002', $byDept['data'][0]['employee_no']);
        self::assertSame('Natal', $byDept['data'][0]['description']);

        $byEmployee = $this->jsonPayload('api/v1/attendance/report?start_date=2026-12-01&end_date=2026-12-02&employee_ids[]=1');
        self::assertSame(2, $byEmployee['meta']['total']);
        self::assertSame([1, 1], array_column($byEmployee['data'], 'employee_id'));
    }

    /**
     * Raw Data mengembalikan tap mentah terurut menurun beserta info mesin dan nama fallback.
     */
    public function testRawDataReturnsOrderedPunchesAndFiltersByPins(): void
    {
        $payload = $this->jsonPayload('api/v1/raw-data?start_date=2026-12-01&end_date=2026-12-01');

        self::assertSame(3, $payload['meta']['total']);
        self::assertSame([2, 3, 1], array_column($payload['data'], 'id'));
        self::assertSame('9999', $payload['data'][1]['pin']);
        self::assertNull($payload['data'][1]['employee_id']);
        self::assertSame('User Mesin', $payload['data'][1]['name']);
        self::assertSame('SN001', $payload['data'][0]['device_serial_number']);
        self::assertSame(0, $payload['data'][0]['status_code']);
        self::assertSame(1, $payload['data'][0]['verify_type']);
        self::assertNull($payload['data'][0]['work_code']);

        $filtered = $this->jsonPayload('api/v1/raw-data?start_date=2026-12-01&end_date=2026-12-01&pins[]=1001&per_page=1&page=2');
        self::assertSame(2, $filtered['meta']['total']);
        self::assertSame(2, $filtered['meta']['total_pages']);
        self::assertSame(2, $filtered['meta']['page']);
        self::assertCount(1, $filtered['data']);
        self::assertSame(1, $filtered['data'][0]['id']);
        self::assertSame('E001', $filtered['data'][0]['employee_no']);
        self::assertSame('Andi Pratama', $filtered['data'][0]['name']);
    }

    /**
     * Endpoint baca mendukung filter `employee_nos[]` sebagai kunci bisnis lintas aplikasi.
     *
     * Ini memungkinkan klien kepegawaian memfilter langsung dengan `employee_no`
     * tanpa mengetahui `employee_id` internal atau PIN mesin.
     */
    public function testReadEndpointsAcceptEmployeeNosFilter(): void
    {
        $employees = $this->jsonPayload('api/v1/employees?employee_nos[]=E001');
        self::assertSame(1, $employees['meta']['total']);
        self::assertSame('E001', $employees['data'][0]['employee_no']);
        self::assertSame('1001', $employees['data'][0]['pin']);

        $report = $this->jsonPayload('api/v1/attendance/report?start_date=2026-12-01&end_date=2026-12-02&employee_nos[]=E001');
        self::assertSame(2, $report['meta']['total']);
        self::assertSame([1, 1], array_column($report['data'], 'employee_id'));
        self::assertSame(['E001', 'E001'], array_column($report['data'], 'employee_no'));

        $raw = $this->jsonPayload('api/v1/raw-data?start_date=2026-12-01&end_date=2026-12-01&employee_nos[]=E001');
        self::assertSame(2, $raw['meta']['total']);
        self::assertSame(['1001', '1001'], array_column($raw['data'], 'pin'));
        self::assertSame(['E001', 'E001'], array_column($raw['data'], 'employee_no'));
    }

    /**
     * Kombinasi `employee_nos` dengan filter ID/PIN ditolak agar tidak ambigu.
     */
    public function testAmbiguousEmployeeFilterCombinationReturns422(): void
    {
        $cases = [
            'api/v1/employees?employee_nos[]=E001&employee_ids[]=1',
            'api/v1/attendance/report?start_date=2026-12-01&end_date=2026-12-01&employee_nos[]=E001&employee_ids[]=1',
            'api/v1/raw-data?start_date=2026-12-01&end_date=2026-12-01&employee_nos[]=E001&pins[]=1001',
        ];

        foreach ($cases as $path) {
            $response = $this->withHeaders($this->bearer(self::TOKEN_READ))->get($path)->response();
            self::assertSame(422, $response->getStatusCode(), $path);
            $payload = json_decode($response->getBody(), true);
            self::assertSame('VALIDATION_ERROR', $payload['error']['code'] ?? '', $path);
            self::assertArrayHasKey('employee_nos', $payload['error']['details'] ?? [], $path);
        }
    }

    /**
     * `employee_nos` yang tidak dikenal menghasilkan 422 yang jelas.
     */
    public function testUnknownEmployeeNoReturns422(): void
    {
        $response = $this->withHeaders($this->bearer(self::TOKEN_READ))
            ->get('api/v1/raw-data?start_date=2026-12-01&end_date=2026-12-01&employee_nos[]=TIDAK-ADA')
            ->response();

        self::assertSame(422, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        self::assertSame('VALIDATION_ERROR', $payload['error']['code'] ?? '');
        self::assertStringContainsString('TIDAK-ADA', (string) ($payload['error']['details']['employee_nos'] ?? ''));
    }

    /**
     * Endpoint baca tidak pernah menulis `raw_logs` maupun `attendance_daily`, termasuk baris terkunci.
     */
    public function testReadEndpointsNeverWriteProtectedTables(): void
    {
        $this->db->table('attendance_daily')->insertBatch([
            array_merge($this->attendanceRow(5, 1, '2026-12-03', 'HADIR', 0, 0, 480, 0), ['is_locked' => 1]),
            array_merge($this->attendanceRow(6, 3, '2026-12-03', 'HADIR', 0, 0, 480, 0), ['is_manual_override' => 1]),
        ]);

        $before = [
            'raw_logs'         => $this->db->table('raw_logs')->orderBy('id', 'ASC')->get()->getResultArray(),
            'attendance_daily' => $this->db->table('attendance_daily')->orderBy('id', 'ASC')->get()->getResultArray(),
        ];

        $payload = $this->jsonPayload('api/v1/attendance/report?start_date=2026-12-01&end_date=2026-12-03&per_page=20');
        self::assertSame(5, $payload['meta']['total']);
        self::assertSame(1, $payload['data'][3]['is_locked']);
        self::assertSame(1, $payload['data'][4]['is_manual_override']);
        $this->jsonPayload('api/v1/raw-data?start_date=2026-12-01&end_date=2026-12-01');
        $this->jsonPayload('api/v1/employees');

        $after = [
            'raw_logs'         => $this->db->table('raw_logs')->orderBy('id', 'ASC')->get()->getResultArray(),
            'attendance_daily' => $this->db->table('attendance_daily')->orderBy('id', 'ASC')->get()->getResultArray(),
        ];

        self::assertSame($before, $after);
    }

    /**
     * Parameter tidak sah menghasilkan 422 JSON dengan detail per field.
     */
    public function testInvalidParametersReturn422WithFieldDetails(): void
    {
        $cases = [
            'api/v1/attendance/report' => ['start_date', 'end_date'],
            'api/v1/attendance/report?start_date=2026-12-01&end_date=2027-01-01' => ['end_date'],
            'api/v1/raw-data?start_date=2026-12-02&end_date=2026-12-01' => ['end_date'],
            'api/v1/employees?per_page=501' => ['per_page'],
            'api/v1/employees?department_id=abc' => ['department_id'],
            'api/v1/raw-data?start_date=2026-12-01&end_date=2026-12-01&pins[]=111111111111111111111' => ['pins'],
        ];

        foreach ($cases as $path => $expectedFields) {
            $response = $this->withHeaders($this->bearer(self::TOKEN_READ))->get($path)->response();

            self::assertSame(422, $response->getStatusCode(), $path);
            self::assertSame('VALIDATION_ERROR', $this->errorCode($response->getBody()), $path);

            $payload = json_decode($response->getBody(), true);

            foreach ($expectedFields as $field) {
                self::assertArrayHasKey($field, $payload['error']['details'], $path);
            }
        }
    }

    /**
     * Metode selain GET ditolak 405 JSON tanpa mengubah data.
     */
    public function testNonGetMethodReturns405Json(): void
    {
        $response = $this->withHeaders($this->bearer(self::TOKEN_READ))
            ->post('api/v1/employees', [])
            ->response();

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('METHOD_NOT_ALLOWED', $this->errorCode($response->getBody()));
    }

    /**
     * Halaman di luar total mengembalikan data kosong dan meta yang diminta.
     */
    public function testPageBeyondTotalReturnsEmptyData(): void
    {
        $payload = $this->jsonPayload('api/v1/employees?page=9&per_page=2');

        self::assertSame([], $payload['data']);
        self::assertSame(9, $payload['meta']['page']);
        self::assertSame(2, $payload['meta']['total_pages']);
    }

    /**
     * Mengambil dan mendekode isi respons sukses.
     *
     * @param string $path path relatif endpoint
     *
     * @return array<string, mixed> isi JSON respons
     */
    private function jsonPayload(string $path): array
    {
        $response = $this->withHeaders($this->bearer(self::TOKEN_READ))->get($path)->response();

        self::assertSame(200, $response->getStatusCode(), $path);

        return json_decode($response->getBody(), true);
    }

    /**
     * Membuat header Bearer untuk token uji.
     *
     * @param string $token token mentah klien
     *
     * @return array<string, string> header Authorization
     */
    private function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    /**
     * Mengambil kode error dari isi JSON respons.
     *
     * @param string $body isi respons
     *
     * @return string kode error
     */
    private function errorCode(string $body): string
    {
        return (string) (json_decode($body, true)['error']['code'] ?? '');
    }

    /**
     * Membuat baris klien API uji.
     *
     * @param int    $id          ID klien
     * @param string $code        kode klien
     * @param string $name        nama klien
     * @param string $token       token mentah
     * @param string $scopes      daftar scope
     *
     * @return array<string, mixed> baris siap insert
     */
    private function clientRow(int $id, string $code, string $name, string $token, string $scopes): array
    {
        return [
            'id'                    => $id,
            'client_code'           => $code,
            'name'                  => $name,
            'token_hash'            => hash('sha256', $token),
            'scopes'                => $scopes,
            'allowed_ips'           => null,
            'rate_limit_per_minute' => 0,
            'is_active'             => 1,
            'created_at'            => self::NOW,
            'updated_at'            => null,
        ];
    }

    /**
     * Membuat baris departemen uji.
     *
     * @param int    $id   ID departemen
     * @param string $code kode departemen
     * @param string $name nama departemen
     *
     * @return array<string, mixed> baris siap insert
     */
    private function departmentRow(int $id, string $code, string $name): array
    {
        return [
            'id'         => $id,
            'parent_id'  => null,
            'code'       => $code,
            'name'       => $name,
            'created_at' => self::NOW,
        ];
    }

    /**
     * Membuat baris pegawai uji.
     *
     * @param int    $id           ID pegawai
     * @param string $employeeNo   nomor pegawai
     * @param string $pin          PIN mesin
     * @param string $name         nama pegawai
     * @param int    $departmentId ID departemen
     * @param string $status       status pegawai
     *
     * @return array<string, mixed> baris siap insert
     */
    private function employeeRow(
        int $id,
        string $employeeNo,
        string $pin,
        string $name,
        int $departmentId,
        string $status,
    ): array {
        return [
            'id'            => $id,
            'employee_no'   => $employeeNo,
            'pin'           => $pin,
            'nik'           => null,
            'name'          => $name,
            'device_name'   => null,
            'department_id' => $departmentId,
            'position'      => null,
            'join_date'     => '2025-01-01',
            'resign_date'   => null,
            'status'        => $status,
            'created_at'    => self::NOW,
            'updated_at'    => null,
        ];
    }

    /**
     * Membuat satu baris log mentah uji.
     *
     * @param int      $id         ID log
     * @param string   $pin        PIN mesin
     * @param string   $punchTime  waktu tap `Y-m-d H:i:s`
     * @param int|null $employeeId ID pegawai terpetakan, atau null
     *
     * @return array<string, mixed> baris siap insert
     */
    private function rawLogRow(int $id, string $pin, string $punchTime, ?int $employeeId): array
    {
        return [
            'id'           => $id,
            'device_id'    => 1,
            'pin'          => $pin,
            'punch_time'   => $punchTime,
            'status_code'  => 0,
            'verify_type'  => 1,
            'work_code'    => null,
            'raw_line'     => 'log-' . $id,
            'employee_id'  => $employeeId,
            'received_at'  => $punchTime,
            'processed_at' => null,
        ];
    }

    /**
     * Membuat satu baris kehadiran uji.
     *
     * @param int         $id          ID baris
     * @param int         $employeeId  ID pegawai
     * @param string      $workDate    tanggal kerja `Y-m-d`
     * @param string      $status      status kehadiran
     * @param int         $lateMinutes menit terlambat
     * @param int         $earlyMinutes menit pulang cepat
     * @param int         $workMinutes menit kerja
     * @param int         $overtime    menit lembur
     * @param int|null    $exceptionId ID jenis exception, atau null
     *
     * @return array<string, mixed> baris siap insert
     */
    private function attendanceRow(
        int $id,
        int $employeeId,
        string $workDate,
        string $status,
        int $lateMinutes,
        int $earlyMinutes,
        int $workMinutes,
        int $overtime,
        ?int $exceptionId = null,
    ): array {
        return [
            'id'                  => $id,
            'employee_id'         => $employeeId,
            'work_date'           => $workDate,
            'shift_id'            => $status === 'HADIR' ? 1 : null,
            'shift_start'         => $status === 'HADIR' ? $workDate . ' 08:00:00' : null,
            'shift_end'           => $status === 'HADIR' ? $workDate . ' 16:00:00' : null,
            'first_in'            => $employeeId === 1 && $workDate === '2026-12-01' ? $workDate . ' 08:25:00' : null,
            'last_out'            => $employeeId === 1 && $workDate === '2026-12-01' ? $workDate . ' 15:50:00' : null,
            'punch_count'         => $status === 'HADIR' ? 2 : 0,
            'status'              => $status,
            'exception_type_id'   => $exceptionId,
            'late_minutes'        => $lateMinutes,
            'early_leave_minutes' => $earlyMinutes,
            'work_minutes'        => $workMinutes,
            'overtime_minutes'    => $overtime,
            'is_manual_override'  => 0,
            'manual_note'         => null,
            'is_locked'           => 0,
            'calculated_at'       => self::NOW,
            'created_at'          => self::NOW,
        ];
    }
}
