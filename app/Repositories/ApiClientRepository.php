<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;

/**
 * Akses data klien API eksternal dari tabel `api_clients`.
 *
 * Layer: Repository. Query memakai Query Builder ter-bind; tulis data klien
 * dilakukan lewat command `api:create-client`, bukan dari endpoint publik.
 *
 * Aturan bisnis: docs/API.md bagian 1.
 */
final class ApiClientRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Mencari satu klien aktif berdasarkan hash SHA-256 token API.
     *
     * @param string $tokenHash hash SHA-256 heksadesimal token API
     *
     * @return array<string, mixed>|null baris klien aktif, atau null bila tidak ditemukan
     */
    public function findActiveByTokenHash(string $tokenHash): ?array
    {
        $row = $this->db->table('api_clients')
            ->where('token_hash', $tokenHash)
            ->where('is_active', 1)
            ->get()
            ->getRowArray();

        return is_array($row) ? $row : null;
    }

    /**
     * Memeriksa keberadaan kode klien untuk mencegah duplikat.
     *
     * @param string $clientCode kode unik klien API
     *
     * @return bool true bila kode sudah terdaftar
     */
    public function codeExists(string $clientCode): bool
    {
        return $this->db->table('api_clients')
            ->where('client_code', $clientCode)
            ->countAllResults() > 0;
    }

    /**
     * Menyimpan satu baris klien API baru.
     *
     * @param array<string, mixed> $data kolom `api_clients` tanpa `id`
     */
    public function insert(array $data): void
    {
        $this->db->table('api_clients')->insert($data);
    }
}
