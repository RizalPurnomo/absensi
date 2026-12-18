<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RawReportService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use DateTimeImmutable;

/**
 * Menguji filter, pengurutan, dan paginasi laporan Raw Data (T-023).
 *
 * Laporan ini tidak memakai aturan kehadiran, sehingga fixture hanya berisi
 * mesin, pegawai, dan tap mentah pada beberapa tanggal.
 *
 * @internal
 */
final class RawReportServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Waktu acuan data uji. */
    private const NOW = '2026-12-11 12:00:00';

    /** Tanggal laporan utama. */
    private const DATE = '2026-12-11';

    /**
     * Menyiapkan departemen, pegawai, mesin, dan tap mentah.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->table('departments')->insert([
            'id'         => 1,
            'parent_id'  => null,
            'code'       => 'OPS',
            'name'       => 'Operasional',
            'created_at' => self::NOW,
        ]);

        $this->db->table('employees')->insertBatch([
            $this->employeeRow(1, 'E001', '1001', 'Pegawai Satu'),
            $this->employeeRow(2, 'E002', '2002', 'Pegawai Dua'),
        ]);

        $this->db->table('devices')->insertBatch([
            $this->deviceRow(1, 'DEV001', 'Mesin Utama', 'active'),
            $this->deviceRow(2, 'DEV002', 'Mesin Lama', 'disabled'),
            $this->deviceRow(3, 'DEV003', 'Mesin Baru', 'pending'),
        ]);

        $this->db->table('device_users')->insertBatch([
            [
                'device_id'     => 1,
                'pin'           => '1001',
                'name'          => 'Budi Mesin',
                'privilege'     => 0,
                'employee_id'   => 1,
                'push_status'   => 'none',
                'first_seen_at' => self::NOW,
                'last_seen_at'  => self::NOW,
                'created_at'    => self::NOW,
            ],
            [
                'device_id'     => 3,
                'pin'           => '9999',
                'name'          => 'Tamu Mesin',
                'privilege'     => 0,
                'employee_id'   => null,
                'push_status'   => 'none',
                'first_seen_at' => self::NOW,
                'last_seen_at'  => self::NOW,
                'created_at'    => self::NOW,
            ],
        ]);

        $this->db->table('raw_logs')->insertBatch([
            $this->rawRow(1, 1, '1001', '2026-12-11 08:00:00', 1, 1),
            $this->rawRow(2, 1, '1001', '2026-12-11 07:00:00', 1, 15),
            $this->rawRow(3, 2, '2002', '2026-12-11 09:00:00', 2, null),
            $this->rawRow(4, 3, '9999', '2026-12-11 10:00:00', null, 1),
            $this->rawRow(5, 1, '1001', '2026-12-10 08:00:00', 1, 1),
        ]);
    }

    /**
     * Tanggal wajib membatasi hasil dan urutan waktu harus menurun.
     */
    public function testReportFiltersOneDateAndOrdersByPunchTimeDescending(): void
    {
        $result = $this->service()->report(self::DATE, self::DATE, null, null, 1, 25, $this->now());

        self::assertSame(self::DATE, $result['periodStart']);
        self::assertSame(self::DATE, $result['periodEnd']);
        self::assertFalse($result['periodInvalid']);
        self::assertSame(4, $result['total']);
        self::assertSame(
            ['9999', '2002', '1001', '1001'],
            array_map(static fn (array $row): string => (string) $row['pin'], $result['items']),
        );
        self::assertSame('active', (string) $result['items'][2]['device_status']);
        self::assertSame('Pegawai Satu', (string) $result['items'][2]['employee_name']);
        self::assertNull($result['items'][0]['employee_name']);
        self::assertSame('Tamu Mesin', (string) $result['items'][0]['device_user_name']);
        self::assertSame('DEV003', (string) $result['items'][0]['serial_number']);
    }

    /**
     * Filter rentang tanggal, mesin, dan beberapa PIN dapat digabung.
     */
    public function testReportFiltersByPeriodDeviceAndMultiplePins(): void
    {
        $range = $this->service()->report('2026-12-10', '2026-12-11', null, null, 1, 25, $this->now());
        self::assertSame(5, $range['total']);

        $byDevice = $this->service()->report(self::DATE, self::DATE, 1, null, 1, 25, $this->now());
        self::assertSame(2, $byDevice['total']);
        self::assertSame([1, 1], array_map(
            static fn (array $row): int => (int) $row['device_id'],
            $byDevice['items'],
        ));

        $byMultiPins = $this->service()->report('2026-12-10', '2026-12-11', null, ['1001', '2002'], 1, 25, $this->now());
        self::assertSame(4, $byMultiPins['total']);
        self::assertSame(['2002', '1001', '1001', '1001'], array_map(
            static fn (array $row): string => (string) $row['pin'],
            $byMultiPins['items'],
        ));

        $byPin = $this->service()->report(self::DATE, self::DATE, 2, '2002', 1, 25, $this->now());
        self::assertSame(1, $byPin['total']);
        self::assertSame('Pegawai Dua', (string) $byPin['items'][0]['employee_name']);
        self::assertSame('disabled', (string) $byPin['items'][0]['device_status']);
        self::assertNull($byPin['items'][0]['verify_type']);

        $unknown = $this->service()->report(self::DATE, self::DATE, null, '0000', 1, 25, $this->now());
        self::assertSame(0, $unknown['total']);
        self::assertSame([], $unknown['items']);
    }

    /**
     * Tanggal kosong, terbalik, melebihi 31 hari, atau tidak valid memakai hari ini.
     */
    public function testReportDefaultsToTodayForEmptyOrInvalidPeriod(): void
    {
        $empty = $this->service()->report(null, null, null, null, 1, 25, $this->now());
        self::assertSame(self::DATE, $empty['periodStart']);
        self::assertSame(self::DATE, $empty['periodEnd']);
        self::assertFalse($empty['periodInvalid']);

        $invalid = $this->service()->report('2026-02-31', '2026-02-31', null, null, 1, 25, $this->now());
        self::assertSame(self::DATE, $invalid['periodStart']);
        self::assertSame(self::DATE, $invalid['periodEnd']);
        self::assertTrue($invalid['periodInvalid']);
        self::assertSame(4, $invalid['total']);

        $tooLong = $this->service()->report('2026-11-01', '2026-12-15', null, null, 1, 25, $this->now());
        self::assertSame(self::DATE, $tooLong['periodStart']);
        self::assertTrue($tooLong['periodInvalid']);
    }

    /**
     * Paginasi sisi server membatasi baris dan nomor halaman di luar rentang.
     */
    public function testReportPaginatesAndClampsOutOfRangePage(): void
    {
        $first = $this->service()->report(self::DATE, self::DATE, null, null, 1, 3, $this->now());
        self::assertSame(4, $first['total']);
        self::assertSame(1, $first['page']);
        self::assertCount(3, $first['items']);

        $overflow = $this->service()->report(self::DATE, self::DATE, null, null, 99, 3, $this->now());
        self::assertSame(2, $overflow['page']);
        self::assertCount(1, $overflow['items']);
        self::assertSame('1001', (string) $overflow['items'][0]['pin']);
    }

    /**
     * Pilihan filter mesin dan pegawai tarikan mesin dimuat dari tabel masing-masing.
     */
    public function testReportProvidesDeviceAndMachineUserFilterOptions(): void
    {
        $result = $this->service()->report(self::DATE, self::DATE, null, null, 1, 25, $this->now());

        self::assertSame(
            ['Mesin Baru', 'Mesin Lama', 'Mesin Utama'],
            array_map(static fn (array $row): string => (string) $row['name'], $result['devices']),
        );
        self::assertSame(
            ['1001', '9999'],
            array_map(static fn (array $row): string => (string) $row['pin'], $result['deviceUsers']),
        );
    }

    /**
     * Memanggil layanan laporan tanpa instance bersama antar-tes.
     *
     * @return RawReportService layanan baru
     */
    private function service(): RawReportService
    {
        return Services::rawReportService(false);
    }

    /**
     * Membuat waktu acuan data uji.
     *
     * @return DateTimeImmutable waktu `2026-12-11 12:00:00`
     */
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }

    /**
     * Membuat baris pegawai uji.
     *
     * @param int    $id         ID pegawai
     * @param string $employeeNo nomor pegawai
     * @param string $pin        PIN mesin
     * @param string $name       nama pegawai
     *
     * @return array<string, mixed> baris siap insert
     */
    private function employeeRow(int $id, string $employeeNo, string $pin, string $name): array
    {
        return [
            'id'            => $id,
            'employee_no'   => $employeeNo,
            'pin'           => $pin,
            'name'          => $name,
            'department_id' => 1,
            'join_date'     => '2025-01-01',
            'resign_date'   => null,
            'status'        => 'active',
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Membuat baris mesin uji.
     *
     * @param int    $id           ID mesin
     * @param string $serialNumber serial number
     * @param string $name         nama mesin
     * @param string $status       status mesin
     *
     * @return array<string, mixed> baris siap insert
     */
    private function deviceRow(int $id, string $serialNumber, string $name, string $status): array
    {
        return [
            'id'            => $id,
            'serial_number' => $serialNumber,
            'name'          => $name,
            'timezone'      => 'Asia/Jakarta',
            'status'        => $status,
            'created_at'    => self::NOW,
        ];
    }

    /**
     * Membuat satu baris tap mentah.
     *
     * @param int         $id         ID log
     * @param int         $deviceId   ID mesin
     * @param string      $pin        PIN mesin
     * @param string      $punchTime  waktu tap `Y-m-d H:i:s`
     * @param int|null    $employeeId ID pegawai hasil pemetaan, atau null
     * @param int|null    $verifyType nilai verify dari mesin, atau null
     *
     * @return array<string, mixed> baris siap insert
     */
    private function rawRow(
        int $id,
        int $deviceId,
        string $pin,
        string $punchTime,
        ?int $employeeId,
        ?int $verifyType,
    ): array {
        return [
            'id'          => $id,
            'device_id'   => $deviceId,
            'pin'         => $pin,
            'punch_time'  => $punchTime,
            'verify_type' => $verifyType,
            'raw_line'    => $pin . "\t" . $punchTime,
            'employee_id' => $employeeId,
            'received_at' => $punchTime,
        ];
    }
}
