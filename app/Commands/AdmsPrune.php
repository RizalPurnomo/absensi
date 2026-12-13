<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\App;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Command `adms:prune` untuk membersihkan log request mesin absensi.
 *
 * Layer: Command. Batas retensi dan penghapusan berada di
 * `AdmsMaintenanceService`; command hanya membentuk waktu acuan, memanggil
 * service, lalu menampilkan ringkasan atau galat.
 *
 * Aturan bisnis: docs/DATABASE.md (retensi 14 hari) dan
 * docs/ARCHITECTURE.md bagian 3.4.
 */
final class AdmsPrune extends BaseCommand
{
    /**
     * Grup command pada daftar `php spark list`.
     *
     * @var string
     */
    protected $group = 'ADMS';

    /**
     * Nama command.
     *
     * @var string
     */
    protected $name = 'adms:prune';

    /**
     * Deskripsi singkat command.
     *
     * @var string
     */
    protected $description = 'Menghapus log request ADMS yang lebih tua dari batas retensi.';

    /**
     * Contoh pemakaian.
     *
     * @var string
     */
    protected $usage = 'adms:prune';

    /**
     * Menjalankan pembersihan log request dan menampilkan jumlah baris terhapus.
     *
     * Contoh: `php spark adms:prune` menghapus `adms_request_logs` sebelum
     * 14 hari terakhir (nilai dari `adms.requestLogRetentionDays`).
     *
     * @param array<array-key, string|null> $params opsi dari CLI/command helper (tidak dipakai)
     *
     * @return int|null kode keluar 1 bila gagal, null bila berhasil
     */
    public function run(array $params)
    {
        try {
            $deleted = Services::admsMaintenanceService()->pruneRequestLogs($this->now());
        } catch (Throwable $exception) {
            log_message('error', 'adms:prune gagal: {message}', [
                'message' => $exception->getMessage(),
            ]);
            CLI::error('Pembersihan log ADMS gagal: ' . $exception->getMessage());

            return 1;
        }

        CLI::write(sprintf('Log request ADMS dihapus: %d baris.', $deleted), 'green');

        return null;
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
