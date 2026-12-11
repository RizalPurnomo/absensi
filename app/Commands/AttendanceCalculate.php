<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\CalculationService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\App;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Command `attendance:calculate` untuk memproses satu batch antrian kalkulasi.
 *
 * Layer: Command. Seluruh aturan klaim batch, transaksi, dan penulisan hasil
 * berada di `CalculationService`; command hanya membaca opsi, memanggil worker,
 * lalu menampilkan ringkasan atau galat.
 *
 * Aturan bisnis: docs/ARCHITECTURE.md §3.4 dan docs/TASKS.md T-020.
 */
final class AttendanceCalculate extends BaseCommand
{
    /**
     * Grup command pada daftar `php spark list`.
     *
     * @var string
     */
    protected $group = 'Attendance';

    /**
     * Nama command.
     *
     * @var string
     */
    protected $name = 'attendance:calculate';

    /**
     * Deskripsi singkat command.
     *
     * @var string
     */
    protected $description = 'Memproses satu batch antrian kalkulasi kehadiran secara aman untuk banyak worker.';

    /**
     * Contoh pemakaian.
     *
     * @var string
     */
    protected $usage = 'attendance:calculate [--limit=200]';

    /**
     * Daftar opsi command.
     *
     * @var array<string, string>
     */
    protected $options = [
        '--limit' => 'Jumlah maksimum pasangan yang diproses pada eksekusi ini (bawaan 200).',
    ];

    /**
     * Menjalankan satu batch worker dan menampilkan ringkasannya.
     *
     * Contoh: `php spark attendance:calculate --limit=50` memproses paling
     * banyak 50 pasangan pegawai-tanggal dari antrian.
     *
     * @param array<array-key, string|null> $params opsi dari CLI/command helper
     *
     * @return int|null kode keluar 1 bila input gagal, null bila berhasil
     */
    public function run(array $params)
    {
        $limit = $this->batchSize($params);

        if ($limit === false) {
            CLI::error('Opsi --limit harus berupa bilangan bulat positif.');

            return 1;
        }

        try {
            $summary = Services::calculationService()->processBatch($limit, $this->now());
        } catch (Throwable $exception) {
            log_message('error', 'attendance:calculate gagal: {message}', [
                'message' => $exception->getMessage(),
            ]);
            CLI::error('Kalkulasi gagal: ' . $exception->getMessage());

            return 1;
        }

        CLI::write($summary->describe(), 'green');

        return null;
    }

    /**
     * Membaca opsi batas batch.
     *
     * @param array<array-key, string|null> $params opsi command
     *
     * @return int|false jumlah batch positif, atau false bila tidak valid
     */
    private function batchSize(array $params): int|false
    {
        $value = $params['limit'] ?? CLI::getOption('limit');

        if ($value === null) {
            return CalculationService::DEFAULT_BATCH_SIZE;
        }

        if (! is_string($value)) {
            return false;
        }

        $value = trim($value);

        return ctype_digit($value) && (int) $value > 0 ? (int) $value : false;
    }

    /**
     * Membuat waktu sekarang pada zona aplikasi.
     *
     * @return DateTimeImmutable waktu aplikasi (`Asia/Jakarta`)
     */
    private function now(): DateTimeImmutable
    {
        $app = config(App::class);

        return new DateTimeImmutable('now', new DateTimeZone($app->appTimezone));
    }
}
