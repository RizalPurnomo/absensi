<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Akses data laporan Raw Data dari tabel `raw_logs`.
 *
 * Layer: Repository. Query hanya membaca dan selalu ter-bind lewat Query
 * Builder. Pengurutan dan paginasi dilakukan di database agar halaman tetap
 * ringan saat log harian besar; service di atasnya hanya menormalkan filter.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.4 (Raw Data tanpa aturan bisnis).
 */
final class RawLogRepository
{
    /** Kolom laporan beserta data mesin, pegawai, dan nama tarikan mesin. */
    private const REPORT_COLUMNS = 'r.id, r.device_id, r.pin, r.employee_id, r.punch_time, '
        . 'r.status_code, r.verify_type, r.work_code, r.received_at, '
        . 'd.name AS device_name, d.serial_number, d.status AS device_status, '
        . 'e.employee_no, e.name AS employee_name, du.name AS device_user_name';

    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah tap pada satu rentang tanggal sesuai filter.
     *
     * @param string       $startDate tanggal awal `Y-m-d`
     * @param string       $endDate   tanggal akhir `Y-m-d`
     * @param int|null     $deviceId  ID mesin, atau null untuk semua mesin
     * @param list<string> $pins      daftar PIN yang dipilih, atau kosong untuk semua
     *
     * @return int jumlah baris yang cocok
     */
    public function countForRange(string $startDate, string $endDate, ?int $deviceId, array $pins): int
    {
        $builder = $this->db->table('raw_logs r');

        $this->applyFilters($builder, $startDate, $endDate, $deviceId, $pins);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman tap pada satu rentang tanggal.
     *
     * Join ke `devices` selalu ada karena kolom `device_id` wajib; join ke
     * `employees` dan `device_users` bersifat kiri agar tap tanpa pemetaan
     * tetap tampil dan dapat memakai nama hasil tarikan mesin.
     *
     * @param string       $startDate tanggal awal `Y-m-d`
     * @param string       $endDate   tanggal akhir `Y-m-d`
     * @param int|null     $deviceId  ID mesin, atau null untuk semua mesin
     * @param list<string> $pins      daftar PIN yang dipilih, atau kosong untuk semua
     * @param int          $limit     jumlah baris maksimum
     * @param int          $offset    jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris laporan terurut waktu tap menurun
     */
    public function findForRange(
        string $startDate,
        string $endDate,
        ?int $deviceId,
        array $pins,
        int $limit,
        int $offset,
    ): array {
        $builder = $this->db->table('raw_logs r')
            ->select(self::REPORT_COLUMNS)
            ->join('devices d', 'd.id = r.device_id')
            ->join('employees e', 'e.id = r.employee_id', 'left')
            ->join('device_users du', 'du.device_id = r.device_id AND du.pin = r.pin', 'left');

        $this->applyFilters($builder, $startDate, $endDate, $deviceId, $pins);

        $rows = $builder
            ->orderBy('r.punch_time', 'DESC')
            ->orderBy('r.id', 'DESC')
            ->limit(max(1, $limit), max(0, $offset))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengalirkan seluruh tap pada satu rentang tanggal sesuai filter, per potongan.
     *
     * Dipakai export CSV agar hanya satu potongan baris berada di memori pada
     * satu waktu. Pengurutan dan filter sama dengan halaman laporan sehingga
     * isi CSV konsisten dengan tampilan.
     *
     * @param string       $startDate tanggal awal `Y-m-d`
     * @param string       $endDate   tanggal akhir `Y-m-d`
     * @param int|null     $deviceId  ID mesin, atau null untuk semua mesin
     * @param list<string> $pins      daftar PIN yang dipilih, atau kosong untuk semua
     * @param int          $batchSize jumlah baris per potongan (minimal 1)
     *
     * @return iterable<int, array<string, mixed>> baris laporan satu per satu
     */
    public function iterateForRange(
        string $startDate,
        string $endDate,
        ?int $deviceId,
        array $pins,
        int $batchSize = 1000,
    ): iterable {
        $batchSize = max(1, $batchSize);
        $offset    = 0;

        do {
            $rows    = $this->findForRange($startDate, $endDate, $deviceId, $pins, $batchSize, $offset);
            $fetched = count($rows);

            foreach ($rows as $row) {
                yield $row;
            }

            $offset += $fetched;
        } while ($fetched === $batchSize);
    }

    /**
     * Menerapkan filter rentang tanggal, mesin, dan daftar PIN pada builder.
     *
     * Rentang waktu dipakai alih-alih `DATE(punch_time)` agar indeks
     * `raw_logs (pin, punch_time)` tetap dapat digunakan.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder   builder dengan alias tabel `r`
     * @param string                                    $startDate tanggal awal `Y-m-d`
     * @param string                                    $endDate   tanggal akhir `Y-m-d`
     * @param int|null                                  $deviceId  ID mesin, atau null untuk semua
     * @param list<string>                              $pins      daftar PIN, atau kosong untuk semua
     */
    private function applyFilters(
        BaseBuilder $builder,
        string $startDate,
        string $endDate,
        ?int $deviceId,
        array $pins,
    ): void {
        $builder
            ->where('r.punch_time >=', $startDate . ' 00:00:00')
            ->where('r.punch_time <=', $endDate . ' 23:59:59');

        if ($deviceId !== null) {
            $builder->where('r.device_id', $deviceId);
        }

        if ($pins !== []) {
            $builder->whereIn('r.pin', $pins);
        }
    }
}
