<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Membuat tabel master data: holidays, shifts, exception_types, dan
 * employee_exceptions.
 *
 * Tabel `holidays` dibuat dengan SQL eksplisit karena memakai generated column
 * `scope_key` yang belum didukung Forge CI4.
 */
final class CreateMasterDataTables extends Migration
{
    /**
     * Opsi tabel; charset dan collation diambil dari koneksi (utf8mb4).
     *
     * @var array<string, string>
     */
    private const TABLE_OPTIONS = ['ENGINE' => 'InnoDB'];

    /**
     * DDL tabel holidays dengan generated column untuk unique per lingkup.
     */
    private const HOLIDAYS_DDL = <<<'SQL'
        CREATE TABLE holidays (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            holiday_date DATE NOT NULL,
            name VARCHAR(150) NOT NULL,
            type ENUM('national', 'joint_leave', 'company') NOT NULL,
            department_id INT UNSIGNED NULL,
            scope_key INT UNSIGNED GENERATED ALWAYS AS (IFNULL(department_id, 0)) STORED,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_holidays_date_scope (holiday_date, scope_key),
            CONSTRAINT fk_holidays_department FOREIGN KEY (department_id) REFERENCES departments (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        SQL;

    /**
     * Membuat seluruh tabel master data.
     */
    public function up(): void
    {
        $this->createHolidays();
        $this->createShifts();
        $this->createExceptionTypes();
        $this->createEmployeeExceptions();
    }

    /**
     * Menghapus tabel dengan urutan terbalik agar foreign key tidak konflik.
     */
    public function down(): void
    {
        $this->forge->dropTable('employee_exceptions', true);
        $this->forge->dropTable('exception_types', true);
        $this->forge->dropTable('shifts', true);
        $this->forge->dropTable('holidays', true);
    }

    /**
     * Membuat tabel hari libur dengan keunikan tanggal per lingkup.
     */
    private function createHolidays(): void
    {
        $this->db->query(self::HOLIDAYS_DDL);
    }

    /**
     * Membuat tabel shift beserta pengaturan toleransi dan lembur.
     */
    private function createShifts(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'code' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'start_time' => [
                'type' => 'TIME',
            ],
            'end_time' => [
                'type' => 'TIME',
            ],
            'is_overnight' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
            ],
            'checkin_open_before_min' => [
                'type'       => 'SMALLINT',
                'constraint' => 5,
                'unsigned'   => true,
                'default'    => 180,
            ],
            'checkout_close_after_min' => [
                'type'       => 'SMALLINT',
                'constraint' => 5,
                'unsigned'   => true,
                'default'    => 360,
            ],
            'late_tolerance_min' => [
                'type'       => 'SMALLINT',
                'constraint' => 5,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'early_leave_tolerance_min' => [
                'type'       => 'SMALLINT',
                'constraint' => 5,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'break_start' => [
                'type' => 'TIME',
                'null' => true,
            ],
            'break_duration_min' => [
                'type'       => 'SMALLINT',
                'constraint' => 5,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'min_work_min' => [
                'type'       => 'SMALLINT',
                'constraint' => 5,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'overtime_min_min' => [
                'type'       => 'SMALLINT',
                'constraint' => 5,
                'unsigned'   => true,
                'default'    => 30,
            ],
            'overtime_step_min' => [
                'type'       => 'SMALLINT',
                'constraint' => 5,
                'unsigned'   => true,
                'default'    => 30,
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
        $this->forge->addKey('code', false, true, 'uq_shifts_code');
        $this->forge->createTable('shifts', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel jenis izin/cuti beserta pengaruhnya pada kehadiran.
     */
    private function createExceptionTypes(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'code' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'counts_as_present' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
            ],
            'is_paid' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
            ],
            'requires_attachment' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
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
        $this->forge->addKey('code', false, true, 'uq_exception_types_code');
        $this->forge->createTable('exception_types', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel pengajuan izin/cuti pegawai beserta status approval.
     */
    private function createEmployeeExceptions(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'employee_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'exception_type_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'start_date' => [
                'type' => 'DATE',
            ],
            'end_date' => [
                'type' => 'DATE',
            ],
            'start_time' => [
                'type' => 'TIME',
                'null' => true,
            ],
            'end_time' => [
                'type' => 'TIME',
                'null' => true,
            ],
            'reason' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'attachment_path' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['pending', 'approved', 'rejected'],
                'default'    => 'pending',
            ],
            'approved_by' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'null'       => true,
            ],
            'approved_at' => [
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
        $this->forge->addKey(
            ['employee_id', 'start_date', 'end_date'],
            false,
            false,
            'idx_exceptions_employee_dates',
        );
        $this->forge->addForeignKey('employee_id', 'employees', 'id', '', '', 'fk_exceptions_employee');
        $this->forge->addForeignKey(
            'exception_type_id',
            'exception_types',
            'id',
            '',
            '',
            'fk_exceptions_type',
        );
        $this->forge->addForeignKey('approved_by', 'users', 'id', '', '', 'fk_exceptions_approver');
        $this->forge->createTable('employee_exceptions', false, self::TABLE_OPTIONS);
    }
}
