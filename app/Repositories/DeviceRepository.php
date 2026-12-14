<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * Akses data untuk halaman manajemen device.
 *
 * Layer: Repository. Seluruh query ter-bind memakai Query Builder; service di
 * atasnya mengurus aturan status, antrian kalkulasi, dan penyusunan pesan.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.3 dan docs/DATABASE.md.
 */
final class DeviceRepository
{
    /** Kolom device yang ditampilkan pada daftar dan detail. */
    private const DEVICE_COLUMNS = 'id, serial_number, name, location, ip_address, timezone, firmware, '
        . 'push_version, last_seen_at, last_attlog_stamp, last_operlog_stamp, status, created_at, updated_at';

    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Menghitung jumlah device yang cocok dengan filter.
     *
     * @param string      $search kata kunci serial/nama/lokasi, atau string kosong
     * @param string|null $status status device yang dipilih, atau null untuk semua
     *
     * @return int jumlah baris yang cocok
     */
    public function countFiltered(string $search, ?string $status): int
    {
        $builder = $this->db->table('devices');

        $this->applyFilters($builder, $search, $status);

        return $builder->countAllResults();
    }

    /**
     * Mengambil satu halaman device terurut berdasarkan nama.
     *
     * @param string      $search kata kunci serial/nama/lokasi, atau string kosong
     * @param string|null $status status device yang dipilih, atau null untuk semua
     * @param int         $limit  jumlah baris maksimum
     * @param int         $offset jumlah baris yang dilewati
     *
     * @return list<array<string, mixed>> baris device
     */
    public function findPage(string $search, ?string $status, int $limit, int $offset): array
    {
        $builder = $this->db->table('devices')
            ->select(self::DEVICE_COLUMNS);

        $this->applyFilters($builder, $search, $status);

        $rows = $builder
            ->orderBy('name', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil seluruh device ringkas untuk pilihan filter laporan.
     *
     * @return list<array<string, mixed>> device terurut berdasarkan nama
     */
    public function findOptions(): array
    {
        $rows = $this->db->table('devices')
            ->select('id, name, serial_number, status')
            ->orderBy('name', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil seluruh device aktif untuk penjadwalan tarik data pengguna.
     *
     * Hanya device `active` yang melakukan polling `getrequest`; device
     * `pending`/`disabled` akan menahan perintah selamanya.
     *
     * @return list<array{id: int, serial_number: string}> device aktif terurut berdasarkan ID
     */
    public function findActiveDevices(): array
    {
        $rows = $this->db->table('devices')
            ->select('id, serial_number')
            ->where('status', 'active')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'id'            => (int) $row['id'],
                'serial_number' => (string) $row['serial_number'],
            ],
            $rows,
        );
    }

    /**
     * Mencari satu device berdasarkan ID.
     *
     * @param int $id ID device
     *
     * @return array<string, mixed>|null baris device, atau null bila tidak ada
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->table('devices')
            ->select(self::DEVICE_COLUMNS)
            ->where('id', $id)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mengubah status device dan waktu pembaruan.
     *
     * @param int               $id     ID device
     * @param string            $status status baru
     * @param DateTimeImmutable $now    waktu perubahan
     */
    public function updateStatus(int $id, string $status, DateTimeImmutable $now): void
    {
        $this->db->table('devices')->where('id', $id)->update([
            'status'     => $status,
            'updated_at' => $now->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Menambahkan perintah baru ke antrian `device_commands`.
     *
     * @param int               $deviceId    ID device tujuan
     * @param string            $commandText teks perintah untuk mesin
     * @param DateTimeImmutable $now         waktu penambahan
     *
     * @return int ID perintah yang dibuat
     */
    public function insertCommand(int $deviceId, string $commandText, DateTimeImmutable $now): int
    {
        $this->db->table('device_commands')->insert([
            'device_id'    => $deviceId,
            'command_text' => mb_substr($commandText, 0, 500),
            'status'       => 'pending',
            'created_at'   => $now->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * Memeriksa apakah perintah yang sama masih menunggu dikirim atau diakui.
     *
     * Status `sent` ikut dianggap aktif karena mesin bisa saja belum sempat
     * mengirim `devicecmd`; menambah perintah baru saat itu hanya menumpuk.
     *
     * @param int    $deviceId    ID device tujuan
     * @param string $commandText teks perintah yang dibandingkan persis
     *
     * @return bool true bila masih ada perintah `pending`/`sent` dengan teks sama
     */
    public function hasActiveCommand(int $deviceId, string $commandText): bool
    {
        return $this->db->table('device_commands')
            ->where('device_id', $deviceId)
            ->where('command_text', $commandText)
            ->whereIn('status', ['pending', 'sent'])
            ->countAllResults() > 0;
    }

    /**
     * Mengambil request ADMS terakhir untuk satu serial number.
     *
     * Body dipotong 500 karakter pertama agar halaman detail tetap ringan.
     *
     * @param string $serialNumber serial number device
     * @param int    $limit        jumlah baris maksimum
     *
     * @return list<array<string, mixed>> log request terbaru lebih dulu
     */
    public function findRecentRequestLogs(string $serialNumber, int $limit): array
    {
        $rows = $this->db->table('adms_request_logs')
            ->select('id, method, path, query_string, LEFT(body, 500) AS body_excerpt, created_at', false)
            ->where('serial_number', $serialNumber)
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil perintah terakhir untuk satu device.
     *
     * @param int $deviceId ID device
     * @param int $limit    jumlah baris maksimum
     *
     * @return list<array<string, mixed>> perintah terbaru lebih dulu
     */
    public function findRecentCommands(int $deviceId, int $limit): array
    {
        $rows = $this->db->table('device_commands')
            ->select('id, command_text, status, return_code, sent_at, acked_at, created_at')
            ->where('device_id', $deviceId)
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): array => (array) $row, $rows);
    }

    /**
     * Mengambil pasangan pegawai-tanggal dari log yang belum diproses.
     *
     * Hanya log yang sudah terpetakan ke pegawai yang dapat memicu kalkulasi;
     * log tanpa `employee_id` diabaikan sampai pemetaan PIN dilakukan.
     *
     * @param int $deviceId ID device
     *
     * @return list<array{employee_id: int, work_date: string}> pasangan unik
     */
    public function findUnprocessedPunchDates(int $deviceId): array
    {
        $rows = $this->db->table('raw_logs')
            ->select('DISTINCT employee_id, DATE(punch_time) AS work_date', false)
            ->where('device_id', $deviceId)
            ->where('processed_at', null)
            ->where('employee_id IS NOT NULL', null, false)
            ->orderBy('employee_id', 'ASC')
            ->orderBy('work_date', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'employee_id' => (int) $row['employee_id'],
                'work_date'   => (string) $row['work_date'],
            ],
            $rows,
        );
    }

    /**
     * Menerapkan filter pencarian dan status pada query device.
     *
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder query builder tabel devices
     * @param string                                    $search  kata kunci, atau string kosong
     * @param string|null                               $status  status device, atau null
     */
    private function applyFilters(BaseBuilder $builder, string $search, ?string $status): void
    {
        $keyword = trim($search);

        if ($keyword !== '') {
            $builder->groupStart()
                ->like('serial_number', $keyword)
                ->orLike('name', $keyword)
                ->orLike('location', $keyword)
                ->groupEnd();
        }

        if ($status !== null && $status !== '') {
            $builder->where('status', $status);
        }
    }
}
