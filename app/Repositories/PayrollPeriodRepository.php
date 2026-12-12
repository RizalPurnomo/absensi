<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * Akses data periode payroll dan status pengunciannya.
 *
 * Layer: Repository. Periode dibuat saat pertama kali dikunci; baris yang sama
 * dipakai kembali ketika rentang tanggal yang sama dipilih lagi.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §5 dan §7, docs/DATABASE.md.
 */
final class PayrollPeriodRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Mencari periode berdasarkan rentang tanggal persis.
     *
     * @param string $start tanggal awal `Y-m-d`
     * @param string $end   tanggal akhir `Y-m-d`
     *
     * @return array<string, mixed>|null baris periode, atau null bila belum ada
     */
    public function findByRange(string $start, string $end): ?array
    {
        $row = $this->db->table('payroll_periods')
            ->where('period_start', $start)
            ->where('period_end', $end)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mencari satu periode berdasarkan ID.
     *
     * @param int $id ID periode payroll
     *
     * @return array<string, mixed>|null baris periode, atau null bila tidak ada
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->table('payroll_periods')->where('id', $id)->get(1)->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mengambil periode payroll terbaru untuk daftar kunci pada halaman Calculate.
     *
     * @param int $limit jumlah baris maksimum
     *
     * @return list<array<string, mixed>> baris periode terurut tanggal awal menurun
     */
    public function findRecent(int $limit): array
    {
        $rows = $this->db->table('payroll_periods p')
            ->select(
                'p.id, p.period_start, p.period_end, p.locked_at, p.locked_by, '
                . 'p.created_at, p.updated_at, u.name AS locked_by_name',
            )
            ->join('users u', 'u.id = p.locked_by', 'left')
            ->orderBy('p.period_start', 'DESC')
            ->orderBy('p.id', 'DESC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Membuat baris periode payroll baru.
     *
     * @param string            $start tanggal awal `Y-m-d`
     * @param string            $end   tanggal akhir `Y-m-d`
     * @param DateTimeImmutable $now   waktu pembuatan
     *
     * @return int ID periode baru
     */
    public function create(string $start, string $end, DateTimeImmutable $now): int
    {
        $this->db->table('payroll_periods')->insert([
            'period_start' => $start,
            'period_end'   => $end,
            'created_at'   => $now->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * Menandai periode sebagai terkunci.
     *
     * @param int               $id     ID periode
     * @param int               $userId ID admin yang mengunci
     * @param DateTimeImmutable $now    waktu penguncian
     */
    public function lock(int $id, int $userId, DateTimeImmutable $now): void
    {
        $timestamp = $now->format('Y-m-d H:i:s');

        $this->db->table('payroll_periods')->where('id', $id)->update([
            'locked_at'  => $timestamp,
            'locked_by'  => $userId,
            'updated_at' => $timestamp,
        ]);
    }

    /**
     * Membuka kunci periode.
     *
     * @param int               $id  ID periode
     * @param DateTimeImmutable $now waktu pembukaan kunci
     */
    public function unlock(int $id, DateTimeImmutable $now): void
    {
        $this->db->table('payroll_periods')->where('id', $id)->update([
            'locked_at'  => null,
            'locked_by'  => null,
            'updated_at' => $now->format('Y-m-d H:i:s'),
        ]);
    }
}
