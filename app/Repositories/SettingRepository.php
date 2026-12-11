<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;

/**
 * Akses data pengaturan aplikasi berbasis key-value pada tabel `settings`.
 *
 * Layer: Repository. Hanya membaca nilai mentah; interpretasi nilai dan
 * penentuan default berada di `PolicyFactory`/service pemakainya.
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6 dan docs/DATABASE.md.
 */
final class SettingRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Mengambil seluruh pengaturan sebagai peta kunci ke nilai.
     *
     * @return array<string, string> peta `setting_key` ke `setting_value`
     *
     * Contoh: `['late_mode' => 'from_start', 'punch_dedupe_minutes' => '5']`.
     */
    public function all(): array
    {
        $rows = $this->db->table('settings')
            ->select('setting_key, setting_value')
            ->get()
            ->getResultArray();
        $values = [];

        foreach ($rows as $row) {
            $values[(string) $row['setting_key']] = (string) $row['setting_value'];
        }

        return $values;
    }

    /**
     * Mengambil satu nilai pengaturan.
     *
     * @param string $key nama pengaturan
     *
     * @return string|null nilai pengaturan, atau null bila tidak ada
     */
    public function find(string $key): ?string
    {
        $row = $this->db->table('settings')
            ->select('setting_value')
            ->where('setting_key', $key)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (string) $row['setting_value'];
    }
}
