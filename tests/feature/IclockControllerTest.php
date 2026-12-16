<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use Config\Adms;
use Config\Services;
use DateTimeImmutable;
use PHPUnit\Framework\Assert;

/**
 * Menguji endpoint ADMS `/iclock/*` sesuai skenario docs/ADMS_PROTOCOL.md §5.7.
 *
 * @internal
 */
final class IclockControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Serial number yang dipakai mayoritas pengujian. */
    private const SERIAL = 'TEST001';

    /** Waktu acuan data uji. */
    private const NOW = '2026-11-01 00:00:00';

    /**
     * Menyiapkan pengaturan, pegawai, dan cache yang dipakai seluruh tes.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Services::injectMock('cache', new MockCache());

        $this->insertSetting('adms_auto_register', '1');
        $this->insertSetting('company_timezone', 'Asia/Jakarta');

        $this->db->table('departments')->insert([
            'id'         => 1,
            'parent_id'  => null,
            'code'       => 'OPS',
            'name'       => 'Operasional',
            'created_at' => self::NOW,
        ]);

        $this->db->table('employees')->insertBatch([
            $this->employeeRow(1, 'E001', '1001'),
            $this->employeeRow(2, 'E002', '2002'),
            $this->employeeRow(3, 'E003', '1003'),
            $this->employeeRow(4, 'E004', '1005'),
            $this->employeeRow(5, 'E005', '1006'),
        ]);
    }

    /**
     * Memastikan handshake mendaftarkan device baru sebagai `pending`.
     */
    public function testHandshakeRegistersNewDeviceAsPending(): void
    {
        $result = $this->get('iclock/cdata?SN=' . self::SERIAL . '&options=all&pushver=2.4.1');

        $result->assertStatus(200);
        $body = (string) $result->response()->getBody();
        self::assertStringContainsString('GET OPTION FROM: ' . self::SERIAL, $body);
        self::assertStringContainsString("ATTLOGStamp=None\r\n", $body);
        self::assertStringContainsString('TimeZone=7', $body);
        self::assertStringContainsString('text/plain', $result->response()->getHeaderLine('Content-Type'));

        $device = $this->db->table('devices')->where('serial_number', self::SERIAL)->get()->getRowArray();
        self::assertNotNull($device);
        self::assertSame('pending', $device['status']);
        self::assertSame('2.4.1', $device['push_version']);
        self::assertNotNull($device['last_seen_at']);

        $log = $this->requestLogRow('GET', '/iclock/cdata');
        self::assertSame(self::SERIAL, $log['serial_number']);
        self::assertStringContainsString('SN=' . self::SERIAL, (string) $log['query_string']);
    }

    /**
     * Memastikan handshake device yang sudah ada memakai stamp terakhir.
     */
    public function testHandshakeReturnsStoredStamps(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $this->db->table('devices')->where('serial_number', self::SERIAL)->update([
            'last_attlog_stamp' => '123',
            'last_operlog_stamp' => '456',
        ]);

        $result = $this->get('iclock/cdata?SN=' . self::SERIAL . '&options=all');

        $result->assertStatus(200);
        $body = (string) $result->response()->getBody();
        self::assertStringContainsString("ATTLOGStamp=123\r\n", $body);
        self::assertStringContainsString("OPERLOGStamp=456\r\n", $body);
    }

    /**
     * Memastikan device baru ditolak saat auto-register dinonaktifkan.
     */
    public function testHandshakeRejectsNewDeviceWhenAutoRegisterDisabled(): void
    {
        $this->db->table('settings')->where('setting_key', 'adms_auto_register')->update(['setting_value' => '0']);

        $result = $this->get('iclock/cdata?SN=UNKNOWN001&options=all');

        $result->assertStatus(403);
        self::assertSame('ERROR', (string) $result->response()->getBody());
        self::assertSame(0, $this->db->table('devices')->countAllResults());
        self::assertSame(1, $this->db->table('adms_request_logs')->countAllResults());
    }

    /**
     * Memastikan serial number yang tidak sesuai pola ditolak filter.
     */
    public function testFilterRejectsInvalidSerialNumber(): void
    {
        $result = $this->get('iclock/cdata?SN=bad%20serial');

        $result->assertStatus(403);
        self::assertSame('ERROR', (string) $result->response()->getBody());
        self::assertSame(0, $this->db->table('devices')->countAllResults());
    }

    /**
     * Memastikan rate limit per serial number berlaku.
     */
    public function testFilterAppliesRateLimitPerSerialNumber(): void
    {
        $config = config(Adms::class);
        $old    = $config->rateLimitPerMinute;
        $config->rateLimitPerMinute = 1;

        try {
            $this->get('iclock/cdata?SN=RATE001&options=all')->assertStatus(200);
            $blocked = $this->get('iclock/cdata?SN=RATE001&options=all');

            $blocked->assertStatus(429);
            self::assertSame('ERROR', (string) $blocked->response()->getBody());
        } finally {
            $config->rateLimitPerMinute = $old;
        }
    }

    /**
     * Memastikan push ATTLOG menyimpan tap dan push ulang tidak menambah baris.
     */
    public function testPushStoresLogsAndIsIdempotent(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $first = $this->push('iclock/cdata?SN=' . self::SERIAL . '&table=ATTLOG&Stamp=1', $this->fixture('attlog_valid.txt'));
        $first->assertStatus(200);
        self::assertSame('OK', (string) $first->response()->getBody());
        $countAfterFirst = $this->db->table('raw_logs')->countAllResults();
        self::assertSame(3, $countAfterFirst);

        $second = $this->push('iclock/cdata?SN=' . self::SERIAL . '&table=ATTLOG&Stamp=2', $this->fixture('attlog_valid.txt'));
        $second->assertStatus(200);
        self::assertSame($countAfterFirst, $this->db->table('raw_logs')->countAllResults());

        $device = $this->db->table('devices')->where('serial_number', self::SERIAL)->get()->getRowArray();
        self::assertSame('2', $device['last_attlog_stamp']);

        $mapped = $this->db->table('raw_logs')->select('employee_id')->where('pin', '1001')->get()->getRowArray();
        self::assertSame(1, (int) $mapped['employee_id']);

        $logged = $this->requestLogRow('POST', '/iclock/cdata');
        self::assertStringContainsString('1001', (string) $logged['body']);
    }

    /**
     * Memastikan push 500 baris ATTLOG selesai di bawah satu detik.
     */
    public function testPushOfFiveHundredLinesCompletesWithinOneSecond(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $clock = new DateTimeImmutable('2026-11-04 07:00:00');
        $lines = [];

        for ($index = 0; $index < 500; $index++) {
            $lines[] = "1001\t" . $clock->modify('+' . $index . ' seconds')->format('Y-m-d H:i:s') . "\t0\t1\t0";
        }

        $started = microtime(true);
        $result  = $this->push(
            'iclock/cdata?SN=' . self::SERIAL . '&table=ATTLOG&Stamp=1',
            implode("\n", $lines) . "\n",
        );
        $elapsed = microtime(true) - $started;

        $result->assertStatus(200);
        self::assertSame('OK', (string) $result->response()->getBody());
        self::assertSame(500, $this->db->table('raw_logs')->countAllResults());
        self::assertLessThan(1.0, $elapsed, 'Push 500 baris ADMS melebihi 1 detik.');
    }

    /**
     * Memastikan device aktif meng-enqueue tanggal tap dan hari sebelumnya.
     */
    public function testActivePushEnqueuesAttendanceCalculations(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $this->push('iclock/cdata?SN=' . self::SERIAL . '&table=ATTLOG&Stamp=1', $this->fixture('attlog_valid.txt'))
            ->assertStatus(200);

        $rows = $this->db->table('calculation_queue')
            ->select('employee_id, work_date, reason')
            ->orderBy('employee_id')
            ->orderBy('work_date')
            ->get()
            ->getResultArray();

        self::assertCount(4, $rows);
        self::assertSame('raw_log', $rows[0]['reason']);
        self::assertSame(1, (int) $rows[0]['employee_id']);
        self::assertSame('2026-11-03', $rows[0]['work_date']);
        self::assertSame('2026-11-04', $rows[1]['work_date']);
        self::assertSame(2, (int) $rows[2]['employee_id']);
    }

    /**
     * Memastikan baris rusak tidak menggagalkan penyimpanan baris valid.
     */
    public function testPushKeepsValidRowsWhenSomeLinesAreBroken(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $this->push(
            'iclock/cdata?SN=' . self::SERIAL . '&table=ATTLOG&Stamp=1',
            $this->fixture('attlog_with_bad_lines.txt'),
        )->assertStatus(200);

        $pins = array_map(
            static fn (array $row): string => (string) $row['pin'],
            $this->db->table('raw_logs')->select('pin')->orderBy('id')->get()->getResultArray(),
        );

        self::assertSame(['1001', '1003', '1005', '1006'], $pins);
    }

    /**
     * Memastikan device `disabled` tidak menyimpan log maupun antrian.
     */
    public function testDisabledDeviceDoesNotStoreAnything(): void
    {
        $this->insertDevice(self::SERIAL, 'disabled', 1);

        $this->push('iclock/cdata?SN=' . self::SERIAL . '&table=ATTLOG&Stamp=1', $this->fixture('attlog_valid.txt'))
            ->assertStatus(200);

        self::assertSame(0, $this->db->table('raw_logs')->countAllResults());
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());

        $device = $this->db->table('devices')->where('serial_number', self::SERIAL)->get()->getRowArray();
        self::assertNotNull($device['last_seen_at']);
    }

    /**
     * Memastikan device `pending` menyimpan log tetapi belum dikalkulasi.
     */
    public function testPendingDeviceStoresLogsWithoutEnqueue(): void
    {
        $this->insertDevice(self::SERIAL, 'pending', 1);

        $this->push('iclock/cdata?SN=' . self::SERIAL . '&table=ATTLOG&Stamp=1', $this->fixture('attlog_valid.txt'))
            ->assertStatus(200);

        self::assertSame(3, $this->db->table('raw_logs')->countAllResults());
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());
    }

    /**
     * Memastikan tabel selain ATTLOG hanya dicatat lalu dibalas `OK`.
     */
    public function testOtherTablesAreAcknowledgedWithoutRawLogs(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $this->push('iclock/cdata?SN=' . self::SERIAL . '&table=OPERLOG&Stamp=9', "OPERLOG 1\n")
            ->assertStatus(200);

        self::assertSame(0, $this->db->table('raw_logs')->countAllResults());
        self::assertSame(0, $this->db->table('calculation_queue')->countAllResults());

        $log = $this->requestLogRow('POST', '/iclock/cdata');
        self::assertSame("OPERLOG 1\n", $log['body']);
    }

    /**
     * Memastikan push dari serial yang belum terdaftar ditolak.
     */
    public function testPushFromUnregisteredDeviceIsRejected(): void
    {
        $result = $this->push(
            'iclock/cdata?SN=UNKNOWN001&table=ATTLOG&Stamp=1',
            $this->fixture('attlog_valid.txt'),
        );

        $result->assertStatus(403);
        self::assertSame('ERROR', (string) $result->response()->getBody());
        self::assertSame(0, $this->db->table('raw_logs')->countAllResults());
        self::assertSame(1, $this->db->table('adms_request_logs')->countAllResults());
    }

    /**
     * Memastikan getrequest mengambil perintah tertua dan menandainya `sent`.
     */
    public function testGetRequestReturnsOldestPendingCommand(): void
    {
        $deviceId = $this->insertDevice(self::SERIAL, 'active', 1);
        $this->insertCommand($deviceId, 101, 'REBOOT');
        $this->insertCommand($deviceId, 102, 'DATA QUERY ATTLOG');

        $first = $this->get('iclock/getrequest?SN=' . self::SERIAL);
        $first->assertStatus(200);
        self::assertSame('C:101:REBOOT', (string) $first->response()->getBody());

        $command = $this->db->table('device_commands')->where('id', 101)->get()->getRowArray();
        self::assertSame('sent', $command['status']);
        self::assertNotNull($command['sent_at']);

        $second = $this->get('iclock/getrequest?SN=' . self::SERIAL);
        self::assertSame('C:102:DATA QUERY ATTLOG', (string) $second->response()->getBody());

        $third = $this->get('iclock/getrequest?SN=' . self::SERIAL);
        self::assertSame('OK', (string) $third->response()->getBody());
    }

    /**
     * Memastikan laporan hasil perintah mengubah status menjadi done/failed.
     */
    public function testDeviceCmdMarksCommandsDoneOrFailed(): void
    {
        $deviceId = $this->insertDevice(self::SERIAL, 'active', 1);
        $this->insertCommand($deviceId, 101, 'REBOOT', 'sent');
        $this->insertCommand($deviceId, 102, 'DATA QUERY ATTLOG', 'sent');
        $this->insertDeviceUser(1, $deviceId, '1001', 1, 101);
        $this->insertDeviceUser(2, $deviceId, '2002', 2, 102);

        $result = $this->push(
            'iclock/devicecmd?SN=' . self::SERIAL,
            $this->fixture('devicecmd_result.txt'),
        );

        $result->assertStatus(200);
        self::assertSame('OK', (string) $result->response()->getBody());

        $done = $this->db->table('device_commands')->where('id', 101)->get()->getRowArray();
        self::assertSame('done', $done['status']);
        self::assertSame(0, (int) $done['return_code']);
        self::assertNotNull($done['acked_at']);

        $failed = $this->db->table('device_commands')->where('id', 102)->get()->getRowArray();
        self::assertSame('failed', $failed['status']);
        self::assertSame(1, (int) $failed['return_code']);

        $users = $this->db->table('device_users')->orderBy('id', 'ASC')->get()->getResultArray();
        self::assertSame(['done', 'failed'], array_map(
            static fn (array $row): string => (string) $row['push_status'],
            $users,
        ));
    }

    /**
     * Memastikan perintah dengan TAB dikirim apa adanya tanpa memecah baris respons.
     */
    public function testGetRequestPreservesTabInUserUpdateCommand(): void
    {
        $deviceId = $this->insertDevice(self::SERIAL, 'active', 1);
        $this->insertCommand($deviceId, 101, "DATA UPDATE USERINFO PIN=1001\tName=Budi", 'pending');

        $body = (string) $this->get('iclock/getrequest?SN=' . self::SERIAL)->response()->getBody();

        self::assertSame("C:101:DATA UPDATE USERINFO PIN=1001\tName=Budi", $body);
        self::assertStringNotContainsString("\n", $body);
    }

    /**
     * Memastikan device tidak dapat mengubah perintah milik device lain.
     */
    public function testDeviceCmdCannotAcknowledgeAnotherDeviceCommand(): void
    {
        $first  = $this->insertDevice(self::SERIAL, 'active', 1);
        $second = $this->insertDevice('TEST002', 'active', 2);
        $this->insertCommand($second, 201, 'REBOOT', 'sent');

        $this->push(
            'iclock/devicecmd?SN=' . self::SERIAL,
            "ID=201&Return=0&CMD=REBOOT\n",
        )->assertStatus(200);

        $command = $this->db->table('device_commands')->where('id', 201)->get()->getRowArray();
        self::assertSame('sent', $command['status']);
        self::assertNull($command['return_code']);
        self::assertSame($first, 1);
    }

    /**
     * Memastikan setiap handler mencatat request ke `adms_request_logs`.
     */
    public function testEveryEndpointRecordsRequestLog(): void
    {
        $deviceId = $this->insertDevice(self::SERIAL, 'active', 1);
        $this->insertCommand($deviceId, 101, 'REBOOT');

        $this->get('iclock/cdata?SN=' . self::SERIAL . '&options=all');
        $this->push('iclock/cdata?SN=' . self::SERIAL . '&table=ATTLOG&Stamp=1', $this->fixture('attlog_valid.txt'));
        $this->get('iclock/getrequest?SN=' . self::SERIAL);
        $this->push('iclock/devicecmd?SN=' . self::SERIAL, $this->fixture('devicecmd_result.txt'));

        $paths = array_map(
            static fn (array $row): string => (string) $row['path'],
            $this->db->table('adms_request_logs')->select('path')->orderBy('id')->get()->getResultArray(),
        );

        self::assertSame([
            '/iclock/cdata',
            '/iclock/cdata',
            '/iclock/getrequest',
            '/iclock/devicecmd',
        ], $paths);
    }

    /**
     * Menyisipkan satu baris pengaturan.
     *
     * @param string $key   kunci pengaturan
     * @param string $value nilai pengaturan
     */
    private function insertSetting(string $key, string $value): void
    {
        $this->db->table('settings')->insert([
            'setting_key'   => $key,
            'setting_value' => $value,
            'description'   => null,
            'updated_at'    => self::NOW,
        ]);
    }

    /**
     * Menyisipkan device uji dan mengembalikan ID-nya.
     *
     * @param string $serialNumber serial number mesin
     * @param string $status       status device
     * @param int    $id           ID device
     *
     * @return int ID device
     */
    private function insertDevice(string $serialNumber, string $status, int $id): int
    {
        $this->db->table('devices')->insert([
            'id'            => $id,
            'serial_number' => $serialNumber,
            'name'          => 'Mesin ' . $serialNumber,
            'timezone'      => 'Asia/Jakarta',
            'status'        => $status,
            'created_at'    => self::NOW,
        ]);

        return $id;
    }

    /**
     * Menyisipkan satu perintah mesin.
     *
     * @param int    $deviceId ID device tujuan
     * @param int    $id       ID perintah
     * @param string $text     teks perintah
     * @param string $status   status awal perintah
     */
    private function insertCommand(int $deviceId, int $id, string $text, string $status = 'pending'): void
    {
        $this->db->table('device_commands')->insert([
            'id'           => $id,
            'device_id'    => $deviceId,
            'command_text' => $text,
            'status'       => $status,
            'created_at'   => self::NOW,
        ]);
    }

    /**
     * Menyisipkan pengguna mesin yang menunggu hasil perintah.
     *
     * @param int    $id          ID baris device_users
     * @param int    $deviceId    ID device
     * @param string $pin         PIN mesin
     * @param int    $employeeId  ID pegawai
     * @param int    $commandId   ID perintah terakhir
     */
    private function insertDeviceUser(int $id, int $deviceId, string $pin, int $employeeId, int $commandId): void
    {
        $this->db->table('device_users')->insert([
            'id'              => $id,
            'device_id'       => $deviceId,
            'pin'             => $pin,
            'name'            => 'Nama lama',
            'privilege'       => 0,
            'employee_id'     => $employeeId,
            'last_command_id' => $commandId,
            'push_status'     => 'queued',
            'first_seen_at'   => self::NOW,
            'last_seen_at'    => self::NOW,
            'created_at'      => self::NOW,
        ]);
    }

    /**
     * Menyusun baris pegawai uji.
     *
     * @param int    $id   ID pegawai
     * @param string $no   nomor pegawai
     * @param string $pin  PIN mesin
     *
     * @return array<string, mixed> baris siap disisipkan
     */
    private function employeeRow(int $id, string $no, string $pin): array
    {
        return [
            'id'            => $id,
            'employee_no'   => $no,
            'pin'           => $pin,
            'name'          => 'Pegawai ' . $no,
            'department_id' => 1,
            'status'        => 'active',
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Mengirim POST dengan body mentah seperti mesin absensi.
     *
     * @param string $path path beserta query string
     * @param string $body body request
     *
     * @return \CodeIgniter\Test\TestResponse hasil request
     */
    private function push(string $path, string $body)
    {
        return $this->withBody($body)->post($path);
    }

    /**
     * Mengambil baris log request terbaru untuk metode dan path tertentu.
     *
     * @param string $method metode HTTP
     * @param string $path   path endpoint
     *
     * @return array<string, mixed> baris log request
     */
    private function requestLogRow(string $method, string $path): array
    {
        $row = $this->db->table('adms_request_logs')
            ->where('method', $method)
            ->where('path', $path)
            ->orderBy('id', 'DESC')
            ->get(1)
            ->getRowArray();

        Assert::assertNotNull($row, 'Log request tidak ditemukan untuk ' . $method . ' ' . $path);

        return (array) $row;
    }

    /**
     * Membaca fixture protokol ADMS.
     *
     * @param string $name nama file fixture
     *
     * @return string isi fixture
     */
    private function fixture(string $name): string
    {
        $contents = file_get_contents(SUPPORTPATH . 'adms/' . $name);

        Assert::assertNotFalse($contents, 'Fixture tidak dapat dibaca: ' . $name);

        return (string) $contents;
    }
}
