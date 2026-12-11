<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\App;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Command `attendance:nightly` untuk meng-enqueue seluruh pegawai aktif.
 *
 * Layer: Command. Pasangan H-1 dan hari ini dimasukkan agar status ALPHA serta
 * log yang terlambat sinkron ikut dihitung ulang oleh worker berikutnya.
 *
 * Aturan bisnis: docs/ARCHITECTURE.md §3.4.
 */
final class AttendanceNightly extends BaseCommand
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
    protected $name = 'attendance:nightly';

    /**
     * Deskripsi singkat command.
     *
     * @var string
     */
    protected $description = 'Meng-enqueue seluruh pegawai aktif untuk tanggal H-1 dan hari ini.';

    /**
     * Contoh pemakaian.
     *
     * @var string
     */
    protected $usage = 'attendance:nightly';

    /**
     * Menjalankan pekerjaan malam dan menampilkan jumlah pasangan.
     *
     * @param array<array-key, string|null> $params opsi dari CLI/command helper
     *
     * @return int|null selalu null karena pekerjaan tidak memerlukan input
     */
    public function run(array $params)
    {
        $count = Services::calculationService()->enqueueNightly($this->now());

        CLI::write(sprintf('%d pasangan pegawai-tanggal masuk antrian.', $count), 'green');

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
