<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use Config\Services;
use PHPUnit\Framework\Assert;

/**
 * Menguji penerimaan data pengguna mesin (`table=USERINFO`) pada endpoint ADMS.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.4-§5.5 dan acceptance T-031.
 *
 * @internal
 */
final class DeviceUserIngestTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Serial number yang dipakai pengujian. */
    private const SERIAL = 'TEST001';

    /** Waktu acuan data uji. */
    private const NOW = '2026-11-01 00:00:00';

    /**
     * Menyiapkan pengaturan, departemen, pegawai, dan cache.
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
        ]);
    }

    /**
     * Memastikan USERINFO tersimpan dan PIN yang cocok langsung tertaut.
     */
    public function testStoresUserInfoAndLinksKnownPins(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $result = $this->push(self::SERIAL, $this->fixture('userinfo_valid.txt'));

        self::assertSame('OK', (string) $result->response()->getBody());
        self::assertSame(3, $this->db->table('device_users')->countAllResults());

        $budi = $this->userRow('1001');
        self::assertSame('Budi', $budi['name']);
        self::assertSame(0, (int) $budi['privilege']);
        self::assertSame(1, (int) $budi['employee_id']);
        self::assertNotNull($budi['first_seen_at']);
        self::assertNotNull($budi['last_seen_at']);

        $andi = $this->userRow('2002');
        self::assertSame('Andi', $andi['name']);
        self::assertSame(2, (int) $andi['employee_id']);
    }

    /**
     * Memastikan body USERINFO tidak disimpan pada log request.
     */
    public function testUserInfoBodyIsNotStoredInRequestLog(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $this->push(self::SERIAL, $this->fixture('userinfo_key_value.txt'));

        $log = $this->requestLogRow();

        self::assertNull($log['body']);
        self::assertStringNotContainsString('1234', (string) $log['body']);
    }

    /**
     * Memastikan kiriman ulang tidak menggandakan baris dan memperbarui nama.
     */
    public function testRepeatedPushUpdatesNameWithoutDuplicatingRow(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $this->push(self::SERIAL, "1001\tBudi\t0");

        $first = $this->userRow('1001');

        $this->push(self::SERIAL, "1001\tBudi Santoso\t1");

        self::assertSame(1, $this->db->table('device_users')->countAllResults());

        $second = $this->userRow('1001');
        self::assertSame('Budi Santoso', $second['name']);
        self::assertSame(1, (int) $second['privilege']);
        self::assertSame($first['first_seen_at'], $second['first_seen_at']);
        self::assertSame(1, (int) $second['employee_id']);
    }

    /**
     * Memastikan pemetaan pegawai yang sudah ada tidak ditimpa kiriman mesin.
     */
    public function testExistingEmployeeMappingIsPreserved(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $this->push(self::SERIAL, "1001\tBudi\t0");

        $this->db->table('device_users')->where('pin', '1001')->update(['employee_id' => 2]);

        $this->push(self::SERIAL, "1001\tBudi Baru\t0");

        self::assertSame(2, (int) $this->userRow('1001')['employee_id']);
    }

    /**
     * Memastikan baris rusak dilewati tetapi baris valid tetap tersimpan.
     */
    public function testKeepsValidRowsWhenSomeLinesAreBroken(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $result = $this->push(self::SERIAL, $this->fixture('userinfo_with_bad_lines.txt'));

        self::assertSame('OK', (string) $result->response()->getBody());
        self::assertSame(
            ['1002', '1003', '1004'],
            array_map(
                static fn (array $row): string => (string) $row['pin'],
                $this->db->table('device_users')->select('pin')->orderBy('pin')->get()->getResultArray(),
            ),
        );
        self::assertNull($this->userRow('1003')['privilege']);
    }

    /**
     * Memastikan device nonaktif tidak menyimpan data pengguna mesin.
     */
    public function testDisabledDeviceDoesNotStoreUserInfo(): void
    {
        $this->insertDevice(self::SERIAL, 'disabled', 1);

        $result = $this->push(self::SERIAL, "1001\tBudi\t0");

        self::assertSame('OK', (string) $result->response()->getBody());
        self::assertSame(0, $this->db->table('device_users')->countAllResults());
        self::assertNull($this->requestLogRow()['body']);
    }

    /**
     * Memastikan device pending tetap menyimpan data pengguna mesin.
     */
    public function testPendingDeviceStoresUserInfo(): void
    {
        $this->insertDevice(self::SERIAL, 'pending', 1);

        $this->push(self::SERIAL, "1001\tBudi\t0");

        self::assertSame(1, $this->db->table('device_users')->countAllResults());
    }

    /**
     * Memastikan tabel selain USERINFO tetap menyimpan body seperti sebelumnya.
     */
    public function testOtherTableStillStoresBody(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $this->push(self::SERIAL, "OPERLOG 1\n", 'OPERLOG');

        self::assertSame("OPERLOG 1\n", $this->requestLogRow()['body']);
    }

    /**
     * Memastikan payload `table=OPERLOG` berisi baris `USER PIN=...` tersimpan
     * ke `device_users` dan body-nya tidak ditulis ke log request.
     */
    public function testStoresOperlogUserLinesWithoutLoggingBody(): void
    {
        $this->insertDevice(self::SERIAL, 'active', 1);

        $body = implode("\n", [
            "USER PIN=1001\tName=Budi ZKTeco\tPri=0\tPasswd=rahasia\tCard=123456\tGrp=1",
            "USER PIN=9999\tName=Sari Baru\tPri=14\tPasswd=\tCard=",
            "FP PIN=1001\tFID=6\tSize=10\tValid=1\tTMP=AAAA",
        ]);

        $result = $this->push(self::SERIAL, $body, 'OPERLOG');

        self::assertSame('OK', (string) $result->response()->getBody());
        self::assertSame(2, $this->db->table('device_users')->countAllResults());

        $budi = $this->userRow('1001');
        self::assertSame('Budi ZKTeco', $budi['name']);
        self::assertSame(1, (int) $budi['employee_id']);

        $sari = $this->userRow('9999');
        self::assertSame('Sari Baru', $sari['name']);
        self::assertSame(14, (int) $sari['privilege']);
        self::assertNull($sari['employee_id']);

        self::assertNull($this->requestLogRow()['body']);
    }

    /**
     * Mengirim POST cdata dengan body mentah seperti mesin absensi.
     *
     * @param string $serialNumber serial number mesin
     * @param string $body         body request
     * @param string $table        nama tabel
     *
     * @return \CodeIgniter\Test\TestResponse hasil request
     */
    private function push(string $serialNumber, string $body, string $table = 'USERINFO')
    {
        return $this->withBody($body)->post(
            'iclock/cdata?SN=' . $serialNumber . '&table=' . $table,
        );
    }

    /**
     * Mengambil satu baris `device_users` berdasarkan PIN.
     *
     * @param string $pin PIN mesin
     *
     * @return array<string, mixed> baris pengguna mesin
     */
    private function userRow(string $pin): array
    {
        $row = $this->db->table('device_users')
            ->where('pin', $pin)
            ->orderBy('id', 'DESC')
            ->get(1)
            ->getRowArray();

        Assert::assertNotNull($row, 'Baris device_users tidak ditemukan untuk PIN ' . $pin);

        return (array) $row;
    }

    /**
     * Mengambil log request USERINFO terbaru.
     *
     * @return array<string, mixed> baris log request
     */
    private function requestLogRow(): array
    {
        $row = $this->db->table('adms_request_logs')
            ->where('path', '/iclock/cdata')
            ->orderBy('id', 'DESC')
            ->get(1)
            ->getRowArray();

        Assert::assertNotNull($row, 'Log request tidak ditemukan.');

        return (array) $row;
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
     * Menyisipkan device uji.
     *
     * @param string $serialNumber serial number mesin
     * @param string $status       status device
     * @param int    $id           ID device
     */
    private function insertDevice(string $serialNumber, string $status, int $id): void
    {
        $this->db->table('devices')->insert([
            'id'            => $id,
            'serial_number' => $serialNumber,
            'name'          => 'Mesin ' . $serialNumber,
            'timezone'      => 'Asia/Jakarta',
            'status'        => $status,
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Menyusun baris pegawai uji.
     *
     * @param int    $id  ID pegawai
     * @param string $no  nomor pegawai
     * @param string $pin PIN mesin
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
