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
 * Menguji endpoint kirim/ubah/batal cuti dari aplikasi ecuti (T-045).
 *
 * Meliputi scope `leaves:write`, idempotensi `external_id`, enqueue ulang hari
 * terdampak, validasi 422/404/405, serta jaminan tidak menimpa baris
 * `attendance_daily` terkunci/manual override.
 *
 * @internal
 */
final class ApiLeaveEndpointsTest extends CIUnitTestCase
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

    /** Token klien dengan scope tulis cuti. */
    private const TOKEN_LEAVES = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** Waktu acuan data uji. */
    private const NOW = '2026-12-15 12:00:00';

    /**
     * Menyiapkan klien API, master pegawai, jenis exception, dan antrian uji.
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

        $this->db->table('departments')->insert([
            'id'         => 1,
            'code'       => 'OPS',
            'name'       => 'Operasional',
            'created_at' => self::NOW,
        ]);

        $this->db->table('employees')->insertBatch([
            $this->employeeRow(1, 'E001', '1001', 'Andi Pratama'),
            $this->employeeRow(2, 'E002', '1002', 'Budi Santoso'),
        ]);

        $this->db->table('exception_types')->insertBatch([
            $this->typeRow(1, 'CUTI', 'Cuti', 1),
            $this->typeRow(2, 'SAKIT', 'Sakit', 1),
            $this->typeRow(3, 'DINAS', 'Dinas Luar', 0),
        ]);

        $this->db->table('attendance_daily')->insertBatch([
            $this->attendanceRow(1, 1, '2026-12-21', 'HADIR', 0, 0, 480, 0, null, 1),
            $this->attendanceRow(2, 1, '2026-12-22', 'HADIR', 0, 0, 480, 0, null, 0, 1),
        ]);
    }

    /**
     * Endpoint cuti menolak klien tanpa scope `leaves:write` dan metode selain POST.
     */
    public function testLeavesEndpointsRequireLeavesWriteScopeAndPost(): void
    {
        $payload = $this->payload();

        foreach (['api/v1/leaves', 'api/v1/leaves/cancel'] as $path) {
            $denied = $this->withHeaders($this->bearer(self::TOKEN_READ))
                ->post($path, $payload)
                ->response();
            self::assertSame(403, $denied->getStatusCode(), $path);
            self::assertSame('INSUFFICIENT_SCOPE', $this->errorCode($denied->getBody()), $path);

            $method = $this->withHeaders($this->bearer(self::TOKEN_LEAVES))
                ->get($path)
                ->response();
            self::assertSame(405, $method->getStatusCode(), $path);
            self::assertSame('METHOD_NOT_ALLOWED', $this->errorCode($method->getBody()), $path);
        }
    }

    /**
     * Pengajuan baru tersimpan approved dengan sumber ecuti dan mengantrekan seluruh hari.
     */
    public function testCreateLeaveStoresApprovedAndEnqueuesAffectedDays(): void
    {
        $before = $this->attendanceSnapshot();
        $body   = $this->postJson('api/v1/leaves', $this->payload());

        self::assertSame(201, $body['status']);
        self::assertSame([
            'id',
            'external_id',
            'employee_id',
            'exception_type_code',
            'start_date',
            'end_date',
            'reason',
            'status',
            'source',
        ], array_keys($body['json']['data']));
        self::assertSame('ECUTI-2026-001', $body['json']['data']['external_id']);
        self::assertSame(1, $body['json']['data']['employee_id']);
        self::assertSame('CUTI', $body['json']['data']['exception_type_code']);
        self::assertSame('approved', $body['json']['data']['status']);
        self::assertSame('ecuti', $body['json']['data']['source']);

        $row = $this->db->table('employee_exceptions')->where('id', $body['json']['data']['id'])->get()->getRowArray();
        self::assertSame('ecuti', $row['source']);
        self::assertSame('ECUTI-2026-001', $row['external_id']);
        self::assertSame('approved', $row['status']);
        self::assertNull($row['start_time']);
        self::assertNull($row['end_time']);

        $queue = $this->queueRows();
        self::assertSame(['2026-12-21', '2026-12-22', '2026-12-23'], $queue['work_date']);
        self::assertSame(['exception'], array_unique($queue['reason']));
        self::assertSame($before, $this->attendanceSnapshot());
    }

    /**
     * Pengiriman ulang dengan `external_id` sama idempoten dan tidak menambah baris.
     */
    public function testRepeatedCreateIsIdempotent(): void
    {
        $first  = $this->postJson('api/v1/leaves', $this->payload());
        $second = $this->postJson('api/v1/leaves', $this->payload());

        self::assertSame(201, $first['status']);
        self::assertSame(200, $second['status']);
        self::assertSame($first['json']['data']['id'], $second['json']['data']['id']);
        self::assertSame(1, $this->db->table('employee_exceptions')->countAllResults());
        self::assertSame(3, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Pembaruan cuti mengubah baris yang ada dan mengantrekan tanggal lama serta baru.
     */
    public function testUpdateExportsOldAndNewDates(): void
    {
        $first = $this->postJson('api/v1/leaves', $this->payload());
        $this->db->table('calculation_queue')->truncate();

        $updated = $this->postJson('api/v1/leaves', array_merge($this->payload(), [
            'employee_no' => 'E002',
            'start_date'  => '2026-12-24',
            'end_date'    => '2026-12-24',
            'start_time'  => '13:00',
            'end_time'    => '15:00',
            'reason'      => 'Cuti parsial',
        ]));

        self::assertSame(200, $updated['status']);
        self::assertSame($first['json']['data']['id'], $updated['json']['data']['id']);
        self::assertSame(2, $updated['json']['data']['employee_id']);
        self::assertSame('13:00:00', $this->db->table('employee_exceptions')->where('id', $first['json']['data']['id'])->get()->getRowArray()['start_time']);

        $queue = $this->queueRows();
        self::assertSame(['2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24'], $queue['work_date']);
        self::assertSame([1, 1, 1, 2], array_map('intval', $queue['employee_id']));
    }

    /**
     * Pembatalan mengubah status menjadi rejected, mengantrekan ulang, dan idempoten.
     */
    public function testCancelMarksRejectedAndEnqueuesAgainIdempotently(): void
    {
        $created = $this->postJson('api/v1/leaves', $this->payload());
        $this->db->table('calculation_queue')->truncate();

        $first = $this->postJson('api/v1/leaves/cancel', ['external_id' => 'ECUTI-2026-001']);
        self::assertSame(200, $first['status']);
        self::assertSame(['external_id' => 'ECUTI-2026-001', 'status' => 'rejected'], $first['json']['data']);

        $row = $this->db->table('employee_exceptions')->where('id', $created['json']['data']['id'])->get()->getRowArray();
        self::assertSame('rejected', $row['status']);
        self::assertNull($row['approved_at']);
        self::assertSame(['2026-12-21', '2026-12-22', '2026-12-23'], $this->queueRows()['work_date']);

        $second = $this->postJson('api/v1/leaves/cancel', ['external_id' => 'ECUTI-2026-001']);
        self::assertSame(200, $second['status']);
        self::assertSame('rejected', $second['json']['data']['status']);

        $resent = $this->postJson('api/v1/leaves', $this->payload());
        self::assertSame(200, $resent['status']);
        self::assertSame('approved', $resent['json']['data']['status']);
    }

    /**
     * Membatalkan `external_id` yang tidak dikenal menghasilkan 404 JSON.
     */
    public function testCancelUnknownExternalIdReturns404(): void
    {
        $body = $this->postJson('api/v1/leaves/cancel', ['external_id' => 'ECUTI-TIDAK-ADA']);

        self::assertSame(404, $body['status']);
        self::assertSame('NOT_FOUND', $body['json']['error']['code']);
    }

    /**
     * Validasi masukan, pegawai, jenis cuti, dan tumpang tindih menghasilkan 422 per field.
     */
    public function testInvalidInputReturns422WithFieldDetails(): void
    {
        $cases = [
            [array_merge($this->payload(), ['external_id' => '']), 'external_id'],
            [array_merge($this->payload(), ['employee_no' => 'E999']), 'employee_no'],
            [array_merge($this->payload(), ['leave_type' => 'TIDAK_ADA']), 'leave_type'],
            [array_merge($this->payload(), ['leave_type' => 'DINAS']), 'leave_type'],
            [array_merge($this->payload(), ['start_date' => '2026-12-24', 'end_date' => '2026-12-21']), 'end_date'],
            [array_merge($this->payload(), ['start_time' => '13:00']), 'end_time'],
            [array_merge($this->payload(), ['reason' => str_repeat('x', 256)]), 'reason'],
            [array_merge($this->payload(), ['start_time' => '13:00', 'end_time' => '15:00']), 'end_date'],
        ];

        foreach ($cases as [$payload, $field]) {
            $body = $this->postJson('api/v1/leaves', $payload);

            self::assertSame(422, $body['status']);
            self::assertSame('VALIDATION_ERROR', $body['json']['error']['code']);
            self::assertArrayHasKey($field, $body['json']['error']['details']);
        }

        $missingCancel = $this->postJson('api/v1/leaves/cancel', []);
        self::assertSame(422, $missingCancel['status']);
        self::assertArrayHasKey('external_id', $missingCancel['json']['error']['details']);

        $this->db->table('employee_exceptions')->insert([
            'employee_id'       => 1,
            'exception_type_id' => 2,
            'start_date'        => '2026-12-22',
            'end_date'          => '2026-12-24',
            'reason'            => 'Sakit',
            'status'            => 'approved',
            'approved_at'       => self::NOW,
            'created_at'        => self::NOW,
        ]);

        $overlap = $this->postJson('api/v1/leaves', $this->payload());
        self::assertSame(422, $overlap['status']);
        self::assertArrayHasKey('start_date', $overlap['json']['error']['details']);
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Mengirim permintaan POST JSON dengan header Bearer ecuti dan membaca hasilnya.
     *
     * @param string               $path    path endpoint relatif
     * @param array<string, mixed> $payload isi body
     *
     * @return array{status: int, json: array<string, mixed>} kode status dan isi JSON
     */
    private function postJson(string $path, array $payload): array
    {
        $response = $this->withBodyFormat('json')
            ->withHeaders($this->bearer(self::TOKEN_LEAVES))
            ->post($path, $payload)
            ->response();
        $status = $response->getStatusCode();

        return ['status' => $status, 'json' => json_decode($response->getBody(), true)];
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
        return (string) json_decode($body, true)['error']['code'];
    }

    /**
     * Membuat baris klien API uji.
     *
     * @param int    $id          ID klien
     * @param string $code        kode klien
     * @param string $name        nama klien
     * @param string $token       token mentah
     * @param string $scopes      daftar scope dipisah koma
     *
     * @return array<string, mixed> baris `api_clients`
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
            'rate_limit_per_minute' => 60,
            'is_active'             => 1,
            'created_at'            => self::NOW,
        ];
    }

    /**
     * Membuat baris pegawai uji.
     *
     * @param int    $id          ID pegawai
     * @param string $employeeNo  nomor pegawai
     * @param string $pin         PIN mesin
     * @param string $name        nama pegawai
     *
     * @return array<string, mixed> baris `employees`
     */
    private function employeeRow(int $id, string $employeeNo, string $pin, string $name): array
    {
        return [
            'id'            => $id,
            'employee_no'   => $employeeNo,
            'pin'           => $pin,
            'nik'           => '317500000000000' . $id,
            'name'          => $name,
            'department_id' => 1,
            'position'      => 'Staf',
            'join_date'     => '2024-01-01',
            'resign_date'   => null,
            'status'        => 'active',
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Membuat baris jenis exception uji.
     *
     * @param int    $id       ID jenis
     * @param string $code     kode jenis
     * @param string $name     nama jenis
     * @param int    $isActive status aktif
     *
     * @return array<string, mixed> baris `exception_types`
     */
    private function typeRow(int $id, string $code, string $name, int $isActive): array
    {
        return [
            'id'                  => $id,
            'code'                => $code,
            'name'                => $name,
            'counts_as_present'   => 1,
            'is_paid'             => 1,
            'requires_attachment' => 0,
            'is_active'           => $isActive,
            'created_at'          => self::NOW,
        ];
    }

    /**
     * Membuat baris kehadiran harian uji.
     *
     * @param int         $id             ID baris
     * @param int         $employeeId     ID pegawai
     * @param string      $workDate       tanggal kerja
     * @param string      $status         status kehadiran
     * @param int         $lateMinutes    menit terlambat
     * @param int         $earlyMinutes   menit pulang cepat
     * @param int         $workMinutes    menit kerja
     * @param int         $overtimeMinutes menit lembur
     * @param int|null    $exceptionTypeId ID jenis exception
     * @param int         $isLocked       penanda kunci
     * @param int         $isManualOverride penanda override manual
     *
     * @return array<string, mixed> baris `attendance_daily`
     */
    private function attendanceRow(
        int $id,
        int $employeeId,
        string $workDate,
        string $status,
        int $lateMinutes,
        int $earlyMinutes,
        int $workMinutes,
        int $overtimeMinutes,
        ?int $exceptionTypeId = null,
        int $isLocked = 0,
        int $isManualOverride = 0,
    ): array {
        return [
            'id'                  => $id,
            'employee_id'         => $employeeId,
            'work_date'           => $workDate,
            'shift_id'            => null,
            'shift_start'         => null,
            'shift_end'           => null,
            'first_in'            => null,
            'last_out'            => null,
            'punch_count'         => 0,
            'status'              => $status,
            'exception_type_id'   => $exceptionTypeId,
            'late_minutes'        => $lateMinutes,
            'early_leave_minutes' => $earlyMinutes,
            'work_minutes'        => $workMinutes,
            'overtime_minutes'    => $overtimeMinutes,
            'is_manual_override'  => $isManualOverride,
            'manual_note'         => null,
            'is_locked'           => $isLocked,
            'calculated_at'       => self::NOW,
            'created_at'          => self::NOW,
            'updated_at'          => self::NOW,
        ];
    }

    /**
     * Membuat payload sah untuk pengajuan cuti ecuti.
     *
     * @return array<string, string> payload permintaan
     */
    private function payload(): array
    {
        return [
            'external_id' => 'ECUTI-2026-001',
            'employee_no' => 'E001',
            'start_date'  => '2026-12-21',
            'end_date'    => '2026-12-23',
            'reason'      => 'Cuti tahunan',
        ];
    }

    /**
     * Mengambil kolom terpilih dari antrian kalkulasi terurut menaik.
     *
     * @return array<string, list<mixed>> kolom `work_date`, `employee_id`, dan `reason`
     */
    private function queueRows(): array
    {
        $rows = $this->db->table('calculation_queue')->orderBy('id', 'ASC')->get()->getResultArray();

        return [
            'work_date'   => array_column($rows, 'work_date'),
            'employee_id' => array_column($rows, 'employee_id'),
            'reason'      => array_column($rows, 'reason'),
        ];
    }

    /**
     * Mengambil snapshot `attendance_daily` untuk memastikan tidak ditulis endpoint.
     *
     * @return list<array<string, mixed>> seluruh baris terurut berdasarkan ID
     */
    private function attendanceSnapshot(): array
    {
        return $this->db->table('attendance_daily')->orderBy('id', 'ASC')->get()->getResultArray();
    }
}
