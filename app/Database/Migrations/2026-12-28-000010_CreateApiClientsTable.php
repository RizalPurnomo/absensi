<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Membuat tabel klien API eksternal (`api_clients`) untuk integrasi T-043.
 *
 * Token API disimpan sebagai hash SHA-256 dari token acak ber-entropi tinggi,
 * sehingga pencarian bisa memakai indeks unik tanpa menyimpan token mentah.
 * Layer: Database/Migrations.
 */
final class CreateApiClientsTable extends Migration
{
    /** Opsi tabel; charset dan collation diambil dari koneksi (utf8mb4). */
    private const TABLE_OPTIONS = ['ENGINE' => 'InnoDB'];

    /**
     * Membuat tabel `api_clients` beserta indeks uniknya.
     */
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'client_code' => [
                'type'       => 'VARCHAR',
                'constraint' => 40,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'token_hash' => [
                'type'       => 'CHAR',
                'constraint' => 64,
            ],
            'scopes' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
            'allowed_ips' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'rate_limit_per_minute' => [
                'type'       => 'SMALLINT',
                'constraint' => 5,
                'unsigned'   => true,
                'default'    => 60,
            ],
            'is_active' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('client_code', false, true, 'uq_api_clients_code');
        $this->forge->addKey('token_hash', false, true, 'uq_api_clients_token_hash');
        $this->forge->createTable('api_clients', false, self::TABLE_OPTIONS);
    }

    /**
     * Menghapus tabel `api_clients` saat rollback.
     */
    public function down(): void
    {
        $this->forge->dropTable('api_clients', true);
    }
}
