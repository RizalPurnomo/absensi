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
    /** Kolom laporan beserta data mesin dan pegawai hasil join. */
    private const REPORT_COLUMNS = 'r.id, r.device_id, r.pin, r.punch_time, r.verify_type, '
        . 'r.received_at, d.name AS device_name, d.serial_number, d.status AS device_status, '
        . 'e.employee_no, e.name AS employee_name';

    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah tap pada satu tanggal sesuai filter.
     *
     * @param string   $date     tanggal tap `Y-m-d`
     * @param int|null $deviceId ID mesin, atau null untuk semua mesin
     * @param string   $pin      PIN mesin yang dicari, atau string kosong untuk semua
     *
     * @return int jumlah baris yang cocok
     */
    public function countForDate(string $date, ?int $deviceId, string $pin): int
    {
        $builder = $this->db->table('raw_logs r');

        $this->applyFilters($builder, $date, $deviceId, $pin);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman tap pada satu tanggal.
     *
     * Join ke `devices` selalu ada karena kolom `device_id` wajib; join ke
     * `employees` bersifat kiri agar tap dengan PIN belum terpetakan tetap
     * tampil dengan nama kosong.
     *
     * @param string   $date     tanggal tap `Y-m-d`
     * @param int|null $deviceId ID mesin, atau null untuk semua mesin
     * @param string   $pin      PIN mesin yang dicari, atau string kosong untuk semua
     * @param int      $limit    jumlah baris maksimum
     * @param int      $offset   jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris laporan terurut waktu tap menurun
     */
    public function findForDate(
        string $date,
        ?int $deviceId,
        string $pin,
        int $limit,
        int $offset,
    ): array {
        $builder = $this->db->table('raw_logs r')
            ->select(self::REPORT_COLUMNS)
            ->join('devices d', 'd.id = r.device_id')
            ->join('employees e', 'e.id = r.employee_id', 'left');

        $this->applyFilters($builder, $date, $deviceId, $pin);

        $rows = $builder
            ->orderBy('r.punch_time', 'DESC')
            ->orderBy('r.id', 'DESC')
            ->limit(max(1, $limit), max(0, $offset))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengalirkan seluruh tap pada satu tanggal sesuai filter, per potongan.
     *
     * Dipakai export CSV agar hanya satu potongan baris berada di memori pada
     * satu waktu. Pengurutan dan filter sama dengan halaman laporan sehingga
     * isi CSV konsisten dengan tampilan.
     *
     * @param string   $date      tanggal tap `Y-m-d`
     * @param int|null $deviceId  ID mesin, atau null untuk semua mesin
     * @param string   $pin       PIN mesin yang dicari, atau string kosong untuk semua
     * @param int      $batchSize jumlah baris per potongan (minimal 1)
     *
     * @return iterable<int, array<string, mixed>> baris laporan satu per satu
     */
    public function iterateForDate(
        string $date,
        ?int $deviceId,
        string $pin,
        int $batchSize = 1000,
    ): iterable {
        $batchSize = max(1, $batchSize);
        $offset    = 0;

        do {
            $rows    = $this->findForDate($date, $deviceId, $pin, $batchSize, $offset);
            $fetched = count($rows);

            foreach ($rows as $row) {
                yield $row;
            }

            $offset += $fetched;
        } while ($fetched === $batchSize);
    }

    /**
     * Menerapkan filter tanggal, mesin, dan PIN pada builder laporan.
     *
     * Rentang waktu dipakai alih-alih `DATE(punch_time)` agar indeks
     * `raw_logs (pin, punch_time)` tetap dapat digunakan.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder  builder dengan alias tabel `r`
     * @param string      $date     tanggal tap `Y-m-d`
     * @param int|null    $deviceId ID mesin, atau null untuk semua
     * @param string      $pin      PIN mesin, atau string kosong untuk semua
     */
    private function applyFilters(BaseBuilder $builder, string $date, ?int $deviceId, string $pin): void
    {
        $builder
            ->where('r.punch_time >=', $date . ' 00:00:00')
            ->where('r.punch_time <=', $date . ' 23:59:59');

        if ($deviceId !== null) {
            $builder->where('r.device_id', $deviceId);
        }

        if ($pin !== '') {
            $builder->where('r.pin', $pin);
        }
    }
}
