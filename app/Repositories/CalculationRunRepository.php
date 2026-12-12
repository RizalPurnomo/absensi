<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * Akses data audit eksekusi kalkulasi pada tabel `calculation_runs`.
 *
 * Layer: Repository. Satu baris dibuat saat worker memulai batch dan
 * diperbarui saat batch selesai atau gagal sehingga durasi serta hasilnya
 * dapat diaudit tanpa membaca log aplikasi.
 */
final class CalculationRunRepository
{
    /** Status saat batch masih diproses. */
    public const STATUS_RUNNING = 'running';

    /** Status saat seluruh pasangan batch berhasil diproses. */
    public const STATUS_SUCCESS = 'success';

    /** Status saat batch gagal dan di-rollback. */
    public const STATUS_FAILED = 'failed';

    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Mengambil eksekusi kalkulasi terbaru untuk ditampilkan di halaman Calculate.
     *
     * `stats_json` diurai menjadi array agar view tidak perlu melakukan
     * decoding sendiri dan nilai yang rusak tetap ditampilkan sebagai array kosong.
     *
     * @param int $limit jumlah baris maksimum
     *
     * @return list<array<string, mixed>> baris `calculation_runs` beserta kunci `stats`
     */
    public function findRecent(int $limit): array
    {
        $rows = $this->db->table('calculation_runs')
            ->orderBy('id', 'DESC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static function (array $row): array {
            $decoded = is_string($row['stats_json'] ?? null)
                ? json_decode((string) $row['stats_json'], true)
                : null;

            $row['stats'] = is_array($decoded) ? $decoded : [];

            return (array) $row;
        }, $rows);
    }

    /**
     * Mencatat awal eksekusi kalkulasi.
     *
     * @param string            $triggeredBy pemicu eksekusi, misalnya `cron` atau username
     * @param string            $periodStart tanggal awal periode `Y-m-d`
     * @param string            $periodEnd   tanggal akhir periode `Y-m-d`
     * @param DateTimeImmutable $now         waktu mulai
     *
     * @return int ID baris `calculation_runs`
     */
    public function start(
        string $triggeredBy,
        string $periodStart,
        string $periodEnd,
        DateTimeImmutable $now,
    ): int {
        $this->db->table('calculation_runs')->insert([
            'period_start' => $periodStart,
            'period_end'   => $periodEnd,
            'triggered_by' => $triggeredBy,
            'status'       => self::STATUS_RUNNING,
            'started_at'   => $now->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * Menutup eksekusi kalkulasi beserta statistiknya.
     *
     * @param int                  $runId  ID baris `calculation_runs`
     * @param string               $status `success` atau `failed`
     * @param array<string, mixed> $stats  statistik batch yang disimpan sebagai JSON
     * @param DateTimeImmutable    $now    waktu selesai
     */
    public function finish(int $runId, string $status, array $stats, DateTimeImmutable $now): void
    {
        $this->db->table('calculation_runs')->where('id', $runId)->update([
            'status'      => $status,
            'stats_json'  => json_encode($stats, JSON_THROW_ON_ERROR),
            'finished_at' => $now->format('Y-m-d H:i:s'),
        ]);
    }
}
