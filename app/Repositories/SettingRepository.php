<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;

/**
 * Akses data pengaturan aplikasi berbasis key-value pada tabel `settings`.
 *
 * Layer: Repository. Membaca dan menulis nilai mentah; validasi nilai,
 * interpretasi, dan penentuan default berada di `SettingsService`/
 * `PolicyFactory` atau service pemakainya.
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

    /**
     * Mengambil seluruh pengaturan beserta deskripsinya untuk form Settings.
     *
     * @return array<string, array{setting_value: string, description: string|null}>
     *         peta `setting_key` ke nilai dan deskripsi
     */
    public function allWithDescription(): array
    {
        $rows = $this->db->table('settings')
            ->select('setting_key, setting_value, description')
            ->get()
            ->getResultArray();
        $values = [];

        foreach ($rows as $row) {
            $values[(string) $row['setting_key']] = [
                'setting_value' => (string) $row['setting_value'],
                'description'   => $row['description'] === null ? null : (string) $row['description'],
            ];
        }

        return $values;
    }

    /**
     * Menyimpan beberapa nilai pengaturan sekaligus.
     *
     * Baris yang belum ada dibuat baru; baris yang sudah ada hanya diperbarui
     * nilai dan `updated_at`-nya sehingga deskripsi lama tetap dipertahankan.
     * Seluruh penulisan dibungkus transaksi agar satu kegagalan tidak
     * meninggalkan sebagian pengaturan berubah.
     *
     * @param array<string, string> $values    peta `setting_key` ke nilai baru
     * @param string                $updatedAt waktu perubahan format `Y-m-d H:i:s`
     */
    public function saveValues(array $values, string $updatedAt): void
    {
        if ($values === []) {
            return;
        }

        $this->db->transStart();

        foreach ($values as $key => $value) {
            $exists = $this->db->table('settings')
                ->where('setting_key', $key)
                ->countAllResults() > 0;

            if ($exists) {
                $this->db->table('settings')
                    ->where('setting_key', $key)
                    ->update([
                        'setting_value' => $value,
                        'updated_at'    => $updatedAt,
                    ]);

                continue;
            }

            $this->db->table('settings')->insert([
                'setting_key'   => $key,
                'setting_value' => $value,
                'description'   => null,
                'updated_at'    => $updatedAt,
            ]);
        }

        $this->db->transComplete();
    }
}
