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
