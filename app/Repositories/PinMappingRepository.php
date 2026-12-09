<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Akses data untuk pemetaan PIN mesin yang belum terdaftar.
 *
 * Layer: Repository. Seluruh query ter-bind memakai Query Builder; service di
 * atasnya mengurus validasi pegawai, penyusunan tanggal antrian, dan pesan
 * hasil aksi.
 *
 * Aturan bisnis: docs/TASKS.md T-008 dan docs/DATABASE.md.
 */
final class PinMappingRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah PIN berbeda yang masih belum terpetakan.
     *
     * @param string $search kata kunci PIN, atau string kosong untuk semua
     *
     * @return int jumlah PIN berbeda
     */
    public function countUnmappedPins(string $search): int
    {
        $builder = $this->db->table('raw_logs')
            ->select('COUNT(DISTINCT pin) AS total', false)
            ->where('employee_id', null);

        $this->applySearch($builder, $search);

        $row = $builder->get()->getRowArray();

        return $row === null ? 0 : (int) $row['total'];
    }

    /**
     * Mengambil satu halaman PIN belum terdaftar beserta ringkasan tap-nya.
     *
     * @param string $search kata kunci PIN, atau string kosong untuk semua
     * @param int    $limit  jumlah PIN maksimum
     * @param int    $offset jumlah PIN yang dilewati
     *
     * @return list<array<string, mixed>> ringkasan per PIN
     */
    public function findUnmappedPinPage(string $search, int $limit, int $offset): array
    {
        $builder = $this->db->table('raw_logs')
            ->select(
                'pin, COUNT(*) AS tap_count, MIN(punch_time) AS first_tap, '
                . 'MAX(punch_time) AS last_tap, COUNT(DISTINCT device_id) AS device_count',
                false,
            )
            ->where('employee_id', null);

        $this->applySearch($builder, $search);

        $rows = $builder
            ->groupBy('pin')
            ->orderBy('last_tap', 'DESC')
            ->orderBy('pin', 'ASC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil pegawai yang dapat dipilih sebagai tujuan pemetaan PIN.
     *
     * Seluruh pegawai diambil, termasuk yang nonaktif, karena log lama tetap
     * perlu diatribusikan kepada pemiliknya saat masih bekerja.
     *
     * @return list<array<string, mixed>> pegawai terurut berdasarkan nama
     */
    public function findEmployees(): array
    {
        $rows = $this->db->table('employees')
            ->select('id, employee_no, pin, name, status')
            ->orderBy('name', 'ASC')
            ->orderBy('employee_no', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mencari satu pegawai berdasarkan ID.
     *
     * @param int $employeeId ID pegawai
     *
     * @return array<string, mixed>|null baris pegawai, atau null bila tidak ada
     */
    public function findEmployeeById(int $employeeId): ?array
    {
        $row = $this->db->table('employees')
            ->select('id, employee_no, pin, name, status')
            ->where('id', $employeeId)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mengambil tanggal tap unik dari log satu PIN yang belum terpetakan.
     *
     * @param string $pin PIN mesin
     *
     * @return list<string> tanggal `Y-m-d` terurut menaik
     */
    public function findUnmappedPunchDatesByPin(string $pin): array
    {
        $rows = $this->db->table('raw_logs')
            ->select('DISTINCT DATE(punch_time) AS work_date', false)
            ->where('pin', $pin)
            ->where('employee_id', null)
            ->orderBy('work_date', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): string => (string) $row['work_date'],
            $rows,
        );
    }

    /**
     * Mengisi `employee_id` pada seluruh log lama milik satu PIN.
     *
     * Hanya baris yang masih `NULL` yang diperbarui agar pemetaan tidak
     * menimpa atribusi yang sudah ada.
     *
     * @param string $pin        PIN mesin
     * @param int    $employeeId ID pegawai tujuan
     *
     * @return int jumlah baris log yang diperbarui
     */
    public function mapPinToEmployee(string $pin, int $employeeId): int
    {
        $this->db->table('raw_logs')
            ->where('pin', $pin)
            ->where('employee_id', null)
            ->update(['employee_id' => $employeeId]);

        return $this->db->affectedRows();
    }

    /**
     * Menambahkan filter pencarian PIN pada query.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder query builder
     * @param string                                    $search  kata kunci, atau string kosong
     */
    private function applySearch(
        BaseBuilder $builder,
        string $search,
    ): void {
        $keyword = trim($search);

        if ($keyword !== '') {
            $builder->like('pin', $keyword);
        }
    }
}
