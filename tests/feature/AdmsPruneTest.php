<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Adms;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Menguji pembersihan `adms_request_logs` lewat `adms:prune` (acceptance T-030).
 *
 * Retensi default 14 hari mengikuti docs/DATABASE.md dan docs/ARCHITECTURE.md.
 * Batas diuji tepat pada detik ambang agar perilaku inklusif/exklusif tidak
 * berubah tanpa sengaja.
 *
 * @internal
 */
final class AdmsPruneTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Waktu acuan tetap untuk perhitungan ambang retensi. */
    private const NOW = '2026-12-13 03:30:00';

    /**
     * Memastikan service menghapus hanya baris yang lebih tua dari ambang.
     */
    public function testServiceDeletesOnlyLogsOlderThanRetention(): void
    {
        $this->setRetention(14);
        $this->insertRequestLog('SN001', '2026-11-29 03:29:59');
        $this->insertRequestLog('SN002', '2026-11-29 03:30:00');
        $this->insertRequestLog('SN003', '2026-12-13 03:29:00');

        $deleted = Services::admsMaintenanceService(false)->pruneRequestLogs($this->now());

        self::assertSame(1, $deleted);
        self::assertSame(
            ['SN002', 'SN003'],
            array_map(
                static fn (array $row): string => (string) $row['serial_number'],
                $this->db->table('adms_request_logs')->select('serial_number')->orderBy('id')->get()->getResultArray(),
            ),
        );
    }

    /**
     * Memastikan retensi 0 mematikan pembersihan otomatis.
     */
    public function testZeroRetentionKeepsAllLogs(): void
    {
        $this->setRetention(0);
        $this->insertRequestLog('SN001', '2020-01-01 00:00:00');

        $deleted = Services::admsMaintenanceService(false)->pruneRequestLogs($this->now());

        self::assertSame(0, $deleted);
        self::assertSame(1, $this->db->table('adms_request_logs')->countAllResults());
    }

    /**
     * Memastikan command `adms:prune` memakai service dan menghapus log lama.
     */
    public function testCommandPrunesExpiredLogs(): void
    {
        $this->setRetention(1);
        $clock = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
        $this->insertRequestLog('OLD001', $clock->modify('-2 days')->format('Y-m-d H:i:s'));
        $this->insertRequestLog('NEW001', $clock->format('Y-m-d H:i:s'));

        command('adms:prune');

        self::assertSame(
            ['NEW001'],
            array_map(
                static fn (array $row): string => (string) $row['serial_number'],
                $this->db->table('adms_request_logs')->select('serial_number')->orderBy('id')->get()->getResultArray(),
            ),
        );
    }

    /**
     * Mengubah retensi pada instance konfigurasi yang sedang dipakai service.
     *
     * @param int $days jumlah hari retensi
     */
    private function setRetention(int $days): void
    {
        config(Adms::class)->requestLogRetentionDays = $days;
    }

    /**
     * Membuat waktu acuan data uji.
     *
     * @return DateTimeImmutable waktu `2026-12-13 03:30:00` pada zona aplikasi
     */
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW, new DateTimeZone('Asia/Jakarta'));
    }

    /**
     * Menyisipkan satu baris log request ADMS.
     *
     * @param string $serialNumber serial number mesin
     * @param string $createdAt    waktu request diterima `Y-m-d H:i:s`
     */
    private function insertRequestLog(string $serialNumber, string $createdAt): void
    {
        $this->db->table('adms_request_logs')->insert([
            'serial_number' => $serialNumber,
            'method'        => 'GET',
            'path'          => '/iclock/cdata',
            'query_string'  => 'SN=' . $serialNumber,
            'body'          => null,
            'created_at'    => $createdAt,
        ]);
    }
}
