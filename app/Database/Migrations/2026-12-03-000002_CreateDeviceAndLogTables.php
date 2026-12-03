<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Membuat tabel device dan log: devices, device_commands, adms_request_logs,
 * serta raw_logs.
 *
 * `raw_logs` bersifat immutable dan memakai unique key deduplikasi
 * (device_id, pin, punch_time) sesuai docs/DATABASE.md.
 */
final class CreateDeviceAndLogTables extends Migration
{
    /**
     * Opsi tabel; charset dan collation diambil dari koneksi (utf8mb4).
     *
     * @var array<string, string>
     */
    private const TABLE_OPTIONS = ['ENGINE' => 'InnoDB'];

    /**
     * Membuat seluruh tabel device dan log.
     */
    public function up(): void
    {
        $this->createDevices();
        $this->createDeviceCommands();
        $this->createAdmsRequestLogs();
        $this->createRawLogs();
    }

    /**
     * Menghapus tabel dengan urutan terbalik agar foreign key tidak konflik.
     */
    public function down(): void
    {
        $this->forge->dropTable('raw_logs', true);
        $this->forge->dropTable('adms_request_logs', true);
        $this->forge->dropTable('device_commands', true);
        $this->forge->dropTable('devices', true);
    }

    /**
     * Membuat tabel mesin absensi yang terdaftar.
     */
    private function createDevices(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'serial_number' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'location' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => true,
            ],
            'ip_address' => [
                'type'       => 'VARCHAR',
                'constraint' => 45,
                'null'       => true,
            ],
            'timezone' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'default'    => 'Asia/Jakarta',
            ],
            'firmware' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
            ],
            'push_version' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'null'       => true,
            ],
            'last_seen_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'last_attlog_stamp' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'null'       => true,
            ],
            'last_operlog_stamp' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'null'       => true,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['pending', 'active', 'disabled'],
                'default'    => 'pending',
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
        $this->forge->addKey('serial_number', false, true, 'uq_devices_serial');
        $this->forge->createTable('devices', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat antrian perintah dari server ke mesin absensi.
     */
    private function createDeviceCommands(): void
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
            'command_text' => [
                'type'       => 'VARCHAR',
                'constraint' => 500,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['pending', 'sent', 'done', 'failed'],
                'default'    => 'pending',
            ],
            'return_code' => [
                'type'       => 'INT',
                'constraint' => 11,
                'null'       => true,
            ],
            'sent_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'acked_at' => [
                'type' => 'DATETIME',
                'null' => true,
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
        $this->forge->addKey(['device_id', 'status', 'id'], false, false, 'idx_device_commands_pick');
        $this->forge->addForeignKey('device_id', 'devices', 'id', '', '', 'fk_device_commands_device');
        $this->forge->createTable('device_commands', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel log mentah request ADMS (retensi 14 hari).
     */
    private function createAdmsRequestLogs(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'serial_number' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'method' => [
                'type'       => 'VARCHAR',
                'constraint' => 10,
            ],
            'path' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'query_string' => [
                'type'       => 'VARCHAR',
                'constraint' => 500,
                'null'       => true,
            ],
            'body' => [
                'type' => 'MEDIUMTEXT',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('created_at', false, false, 'idx_adms_logs_created');
        $this->forge->createTable('adms_request_logs', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel log tap mesin yang immutable dan terdeduplikasi.
     */
    private function createRawLogs(): void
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
            'punch_time' => [
                'type' => 'DATETIME',
            ],
            'status_code' => [
                'type'       => 'SMALLINT',
                'constraint' => 6,
                'null'       => true,
            ],
            'verify_type' => [
                'type'       => 'SMALLINT',
                'constraint' => 6,
                'null'       => true,
            ],
            'work_code' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'null'       => true,
            ],
            'raw_line' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
            'employee_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'null'       => true,
            ],
            'received_at' => [
                'type' => 'DATETIME',
            ],
            'processed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['device_id', 'pin', 'punch_time'], false, true, 'uq_raw_logs_dedup');
        $this->forge->addKey(['employee_id', 'punch_time'], false, false, 'idx_raw_logs_employee_time');
        $this->forge->addKey(['pin', 'punch_time'], false, false, 'idx_raw_logs_pin_time');
        $this->forge->addKey('processed_at', false, false, 'idx_raw_logs_processed');
        $this->forge->addForeignKey('device_id', 'devices', 'id', '', '', 'fk_raw_logs_device');
        $this->forge->addForeignKey('employee_id', 'employees', 'id', '', '', 'fk_raw_logs_employee');
        $this->forge->createTable('raw_logs', false, self::TABLE_OPTIONS);
    }
}
