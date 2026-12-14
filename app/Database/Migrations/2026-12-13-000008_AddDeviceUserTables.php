<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Menambah tabel `device_users` dan kolom `employees.device_name`.
 *
 * `device_users` menyimpan snapshot pengguna yang dilaporkan mesin absensi
 * (PIN dan nama panggilan) beserta hasil pemetaannya ke pegawai aplikasi.
 * Kolom `employees.device_name` menyimpan nama alternatif yang akan dikirim
 * kembali ke mesin bila nama lengkap terlalu panjang. Password dan card tidak
 * pernah disimpan sehingga tidak dibuatkan kolom.
 *
 * Aturan bisnis: docs/DATABASE.md dan docs/ADMS_PROTOCOL.md §5.4.
 */
final class AddDeviceUserTables extends Migration
{
    /**
     * Opsi tabel; charset dan collation diambil dari koneksi (utf8mb4).
     *
     * @var array<string, string>
     */
    private const TABLE_OPTIONS = ['ENGINE' => 'InnoDB'];

    /**
     * Membuat tabel `device_users` lalu menambah kolom nama mesin pegawai.
     */
    public function up(): void
    {
        $this->createDeviceUsers();
        $this->addEmployeeDeviceName();
    }

    /**
     * Menghapus kolom dan tabel dengan urutan terbalik agar foreign key aman.
     */
    public function down(): void
    {
        $this->forge->dropColumn('employees', 'device_name');
        $this->forge->dropTable('device_users', true);
    }

    /**
     * Membuat snapshot pengguna mesin beserta status sinkron nama.
     */
    private function createDeviceUsers(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'device_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'pin' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => true,
            ],
            'privilege' => [
                'type'       => 'SMALLINT',
                'constraint' => 6,
                'null'       => true,
            ],
            'employee_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'null'       => true,
            ],
            'last_command_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'push_status' => [
                'type'       => 'ENUM',
                'constraint' => ['none', 'queued', 'done', 'failed'],
                'default'    => 'none',
            ],
            'first_seen_at' => [
                'type' => 'DATETIME',
            ],
            'last_seen_at' => [
                'type' => 'DATETIME',
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
                'null'   => true,
            ],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['device_id', 'pin'], false, true, 'uq_device_users_device_pin');
        $this->forge->addKey('pin', false, false, 'idx_device_users_pin');
        $this->forge->addKey('employee_id', false, false, 'idx_device_users_employee');
        $this->forge->addKey('push_status', false, false, 'idx_device_users_push_status');
        $this->forge->addForeignKey('device_id', 'devices', 'id', '', '', 'fk_device_users_device');
        $this->forge->addForeignKey('employee_id', 'employees', 'id', '', '', 'fk_device_users_employee');
        $this->forge->addForeignKey(
            'last_command_id',
            'device_commands',
            'id',
            '',
            '',
            'fk_device_users_last_command',
        );
        $this->forge->createTable('device_users', false, self::TABLE_OPTIONS);
    }

    /**
     * Menambah kolom nama mesin opsional pada tabel pegawai.
     */
    private function addEmployeeDeviceName(): void
    {
        $this->forge->addColumn('employees', [
            'device_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => true,
                'after'      => 'name',
            ],
        ]);
    }
}
