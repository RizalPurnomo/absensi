<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use RuntimeException;

/**
 * Akses data antrian kalkulasi kehadiran.
 *
 * Layer: Repository. Pasangan (employee_id, work_date) bersifat unik sehingga
 * penulisan ulang cukup diabaikan (`INSERT IGNORE`) dan tidak menumpuk.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §5 (pemicu hitung ulang).
 */
final class CalculationQueueRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Mengambil satu batch pasangan dan mengunci barisnya untuk worker.
     *
     * `FOR UPDATE SKIP LOCKED` membuat worker lain melewati baris yang sedang
     * diproses sehingga dua worker tidak pernah mengambil pasangan yang sama.
     * Method ini wajib dipanggil di dalam transaksi yang masih aktif.
     *
     * @param int $limit jumlah maksimum pasangan yang diambil
     *
     * @return list<array{id: int, employee_id: int, work_date: string}> pasangan terkunci
     *
     * @throws RuntimeException bila query batch gagal
     */
    public function lockBatch(int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        $query = $this->db->query(
            'SELECT id, employee_id, work_date FROM calculation_queue ORDER BY id ASC LIMIT ? FOR UPDATE SKIP LOCKED',
            [$limit],
        );

        if ($query === false) {
            throw new RuntimeException('Gagal mengambil batch calculation_queue.');
        }

        $rows = $query->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'id'          => (int) $row['id'],
                'employee_id' => (int) $row['employee_id'],
                'work_date'   => (string) $row['work_date'],
            ],
            $rows,
        );
    }

    /**
     * Menghapus pasangan yang sudah selesai diproses dari antrian.
     *
     * @param list<int> $ids ID baris `calculation_queue`
     */
    public function deleteByIds(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $this->db->table('calculation_queue')->whereIn('id', $ids)->delete();
    }

    /**
     * Menghitung seluruh pasangan yang masih menunggu di antrian.
     *
     * @return int jumlah baris `calculation_queue`
     */
    public function countAll(): int
    {
        return $this->db->table('calculation_queue')->countAllResults();
    }

    /**
     * Menambahkan pasangan pegawai-tanggal ke antrian kalkulasi.
     *
     * @param list<array{employee_id: int, work_date: string}> $pairs pasangan unik yang akan diantrikan
     * @param string                                           $reason alasan singkat, misalnya `raw_log`
     * @param DateTimeImmutable                                $now    waktu penambahan
     *
     * @throws RuntimeException bila penyimpanan batch gagal
     */
    public function enqueue(array $pairs, string $reason, DateTimeImmutable $now): void
    {
        if ($pairs === []) {
            return;
        }

        $rows = array_map(
            static fn (array $pair): array => [
                'employee_id' => $pair['employee_id'],
                'work_date'   => $pair['work_date'],
                'reason'      => $reason,
                'created_at'  => $now->format('Y-m-d H:i:s'),
            ],
            $pairs,
        );

        $saved = $this->db->table('calculation_queue')->ignore(true)->insertBatch($rows);

        if ($saved === false) {
            throw new RuntimeException('Gagal menambahkan pasangan ke calculation_queue.');
        }
    }
}
