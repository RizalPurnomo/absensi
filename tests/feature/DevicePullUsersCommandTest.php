<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * Menguji command `device:pull-users` (acceptance T-032).
 *
 * Command hanya boleh menambah perintah `DATA QUERY USERINFO` untuk device
 * aktif dan tidak menumpuk perintah yang masih menunggu diakui mesin.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.3 dan docs/DEPLOY.md bagian 4.
 *
 * @internal
 */
final class DevicePullUsersCommandTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Waktu acuan data uji. */
    private const NOW = '2026-11-01 00:00:00';

    /** Teks perintah yang diuji. */
    private const COMMAND = 'DATA QUERY USERINFO';

    /**
     * Memastikan hanya device aktif yang menerima perintah baru.
     */
    public function testQueuesCommandOnlyForActiveDevices(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');
        $this->insertDevice(2, 'DEV002', 'pending');
        $this->insertDevice(3, 'DEV003', 'disabled');

        command('device:pull-users');

        self::assertSame(
            [1],
            $this->deviceIdsWithCommand(),
            'Hanya device aktif yang boleh menerima perintah USERINFO.',
        );
    }

    /**
     * Memastikan perintah yang masih menunggu tidak ditumpuk saat cron berulang.
     */
    public function testSkipsDevicesThatAlreadyHaveWaitingCommand(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');
        $this->insertCommand(1, self::COMMAND, 'pending');

        command('device:pull-users');

        self::assertSame(1, $this->db->table('device_commands')->countAllResults());
    }

    /**
     * Memastikan perintah yang sudah dikirim tetapi belum diakui tidak ditumpuk.
     */
    public function testSkipsCommandThatWasSentButNotAcknowledged(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');
        $this->insertCommand(1, self::COMMAND, 'sent');

        command('device:pull-users');

        $row = $this->db->table('device_commands')->where('id', 1)->get()->getRowArray();
        self::assertIsArray($row);
        self::assertSame('sent', (string) $row['status']);
        self::assertSame(1, $this->db->table('device_commands')->countAllResults());
    }

    /**
     * Memastikan perintah `failed`/`done` tidak menghalangi permintaan berikutnya.
     */
    public function testQueuesAgainAfterPreviousCommandFinished(): void
    {
        $this->insertDevice(1, 'DEV001', 'active');
        $this->insertCommand(1, self::COMMAND, 'done');
        $this->insertCommand(1, self::COMMAND, 'failed');

        command('device:pull-users');

        self::assertSame(1, $this->db->table('device_commands')
            ->where('status', 'pending')
            ->countAllResults());
        self::assertSame(3, $this->db->table('device_commands')->countAllResults());
    }

    /**
     * Memastikan cron dapat dijalankan pada instalasi tanpa device aktif.
     */
    public function testRunsWithoutActiveDevices(): void
    {
        $this->insertDevice(1, 'DEV001', 'pending');

        command('device:pull-users');

        self::assertSame(0, $this->db->table('device_commands')->countAllResults());
    }

    /**
     * Mengambil ID device yang memiliki perintah USERINFO `pending`.
     *
     * @return list<int> ID device terurut menaik
     */
    private function deviceIdsWithCommand(): array
    {
        $rows = $this->db->table('device_commands')
            ->select('device_id')
            ->where('command_text', self::COMMAND)
            ->where('status', 'pending')
            ->orderBy('device_id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['device_id'], $rows);
    }

    /**
     * Menyisipkan satu device uji.
     *
     * @param int    $id     ID device
     * @param string $serial serial number
     * @param string $status status device
     */
    private function insertDevice(int $id, string $serial, string $status): void
    {
        $this->db->table('devices')->insert([
            'id'            => $id,
            'serial_number' => $serial,
            'name'          => 'Mesin ' . $serial,
            'timezone'      => 'Asia/Jakarta',
            'status'        => $status,
            'created_at'    => self::NOW,
        ]);
    }

    /**
     * Menyisipkan satu perintah mesin.
     *
     * @param int    $deviceId ID device tujuan
     * @param string $text     teks perintah
     * @param string $status   status perintah
     */
    private function insertCommand(int $deviceId, string $text, string $status): void
    {
        $this->db->table('device_commands')->insert([
            'device_id'    => $deviceId,
            'command_text' => $text,
            'status'       => $status,
            'created_at'   => self::NOW,
        ]);
    }
}
