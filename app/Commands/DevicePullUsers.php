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
 * Command `device:pull-users` untuk meminta daftar pegawai dari semua mesin aktif.
 *
 * Layer: Command. Aturan status device dan pencegahan perintah ganda berada di
 * `DeviceService::queueUserPullForAll()`; command hanya menyediakan waktu acuan
 * dan menampilkan ringkasan atau galat.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.3 dan docs/DEPLOY.md bagian 4.
 */
final class DevicePullUsers extends BaseCommand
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
    protected $name = 'device:pull-users';

    /**
     * Deskripsi singkat command.
     *
     * @var string
     */
    protected $description = 'Mengantrikan permintaan daftar pegawai untuk seluruh mesin aktif.';

    /**
     * Contoh pemakaian.
     *
     * @var string
     */
    protected $usage = 'device:pull-users';

    /**
     * Menjalankan permintaan daftar pegawai untuk seluruh device aktif.
     *
     * Contoh: `php spark device:pull-users` menambah satu perintah
     * `DATA QUERY USERINFO` per device aktif yang belum memilikinya.
     *
     * @param array<array-key, string|null> $params opsi dari CLI/command helper (tidak dipakai)
     *
     * @return int|null kode keluar 1 bila gagal, null bila berhasil
     */
    public function run(array $params)
    {
        try {
            $result = Services::deviceService()->queueUserPullForAll($this->now());
        } catch (Throwable $exception) {
            log_message('error', 'device:pull-users gagal: {message}', [
                'message' => $exception->getMessage(),
            ]);
            CLI::error('Permintaan daftar pegawai gagal: ' . $exception->getMessage());

            return 1;
        }

        CLI::write(sprintf(
            'Device aktif: %d, perintah ditambahkan: %d, dilewati: %d.',
            $result['devices'],
            $result['queued'],
            $result['skipped'],
        ), 'green');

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
