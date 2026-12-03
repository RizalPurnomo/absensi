<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Membuat tabel pendukung: settings dan audit_logs.
 *
 * `settings` hanya memiliki `updated_at`, sedangkan `audit_logs` hanya
 * memiliki `created_at` sesuai docs/DATABASE.md.
 */
final class CreateSupportTables extends Migration
{
    /**
     * Opsi tabel; charset dan collation diambil dari koneksi (utf8mb4).
     *
     * @var array<string, string>
     */
    private const TABLE_OPTIONS = ['ENGINE' => 'InnoDB'];

    /**
     * Membuat tabel settings dan audit_logs.
     */
    public function up(): void
    {
        $this->createSettings();
        $this->createAuditLogs();
    }

    /**
     * Menghapus tabel dengan urutan terbalik dari pembuatannya.
     */
    public function down(): void
    {
        $this->forge->dropTable('audit_logs', true);
        $this->forge->dropTable('settings', true);
    }

    /**
     * Membuat tabel pengaturan aplikasi berbasis key-value.
     */
    private function createSettings(): void
    {
        $this->forge->addField([
            'setting_key' => [
                'type'       => 'VARCHAR',
                'constraint' => 60,
            ],
            'setting_value' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
            'description' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'updated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addKey('setting_key', true);
        $this->forge->createTable('settings', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel jejak audit perubahan data.
     */
    private function createAuditLogs(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'user_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'null'       => true,
            ],
            'action' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'entity' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'entity_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
            ],
            'old_values' => [
                'type' => 'JSON',
                'null' => true,
            ],
            'new_values' => [
                'type' => 'JSON',
                'null' => true,
            ],
            'ip_address' => [
                'type'       => 'VARCHAR',
                'constraint' => 45,
                'null'       => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['entity', 'entity_id'], false, false, 'idx_audit_entity');
        $this->forge->addKey('created_at', false, false, 'idx_audit_created');
        $this->forge->createTable('audit_logs', false, self::TABLE_OPTIONS);
    }
}
