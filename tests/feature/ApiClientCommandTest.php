<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\Mock\MockInputOutput;

/**
 * Menguji pembuatan klien API lewat command `api:create-client` (T-043).
 *
 * @internal
 */
final class ApiClientCommandTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Penangkap keluaran CLI untuk memeriksa pesan command. */
    private MockInputOutput $io;

    /**
     * Memasang penangkap keluaran CLI sebelum tiap pengujian.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->io = new MockInputOutput();
        CLI::setInputOutput($this->io);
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
     * Memastikan token acak hanya dicetak sekali dan database menyimpan hash-nya saja.
     */
    public function testCreatesClientAndPrintsTokenOnce(): void
    {
        command('api:create-client kepegawaian "Aplikasi Kepegawaian" attendance:read');
        $output = $this->stripAnsi($this->io->getOutput());
        $token  = $this->extractToken($output);

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);

        $row = $this->db->table('api_clients')->where('client_code', 'kepegawaian')->get()->getRowArray();

        self::assertNotNull($row);
        self::assertSame(hash('sha256', $token), $row['token_hash']);
        self::assertSame('attendance:read', $row['scopes']);
        self::assertSame(60, (int) $row['rate_limit_per_minute']);
        self::assertSame(1, (int) $row['is_active']);
        self::assertStringNotContainsString($token, json_encode($row));
    }

    /**
     * Memastikan kode klien duplikat ditolak tanpa menimpa klien existing.
     */
    public function testRejectsDuplicateClientCode(): void
    {
        command('api:create-client kepegawaian "Aplikasi Kepegawaian" attendance:read');
        command('api:create-client kepegawaian "Duplikat" attendance:read');

        self::assertStringContainsString('sudah terdaftar', $this->stripAnsi($this->io->getOutput()));
        self::assertSame(1, $this->db->table('api_clients')->countAllResults());
    }

    /**
     * Memastikan scope di luar katalog ditolak tanpa menyimpan baris.
     */
    public function testRejectsUnsupportedScope(): void
    {
        command('api:create-client uji "Klien Uji" attendance:write');

        self::assertStringContainsString('Scope tidak dikenal', $this->stripAnsi($this->io->getOutput()));
        self::assertSame(0, $this->db->table('api_clients')->countAllResults());
    }

    /**
     * Menormalkan keluaran CLI dengan menghapus kode warna dan CRLF.
     *
     * @param string $output keluaran CLI mentah
     *
     * @return string keluaran siap diperiksa
     */
    private function stripAnsi(string $output): string
    {
        $clean = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);

        return str_replace("\r\n", "\n", $clean);
    }

    /**
     * Mengambil token API dari keluaran command.
     *
     * @param string $output keluaran command
     *
     * @return string token API mentah
     */
    private function extractToken(string $output): string
    {
        if (preg_match('/^Token API \(tampil sekali\): ([A-Za-z0-9_-]+)$/m', $output, $match) !== 1) {
            self::fail('Token API tidak ditemukan pada keluaran command.');
        }

        return $match[1];
    }
}
