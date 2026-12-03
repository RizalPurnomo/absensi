<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Membuat tabel organisasi dan akses: departments, employees, dan users.
 *
 * Urutan mengikuti docs/DATABASE.md. Foreign key sirkular
 * `departments.head_employee_id` ditambahkan terakhir setelah tabel
 * `employees` tersedia.
 */
final class CreateOrganizationTables extends Migration
{
    /**
     * Opsi tabel; charset dan collation diambil dari koneksi (utf8mb4).
     *
     * @var array<string, string>
     */
    private const TABLE_OPTIONS = ['ENGINE' => 'InnoDB'];

    /**
     * Membuat tiga tabel organisasi dan foreign key kepala departemen.
     */
    public function up(): void
    {
        $this->createDepartments();
        $this->createEmployees();
        $this->createUsers();
        $this->addDepartmentHeadForeignKey();
    }

    /**
     * Menghapus tabel dengan urutan terbalik agar foreign key tidak konflik.
     */
    public function down(): void
    {
        $this->forge->dropForeignKey('departments', 'fk_departments_head');
        $this->forge->dropTable('users', true);
        $this->forge->dropTable('employees', true);
        $this->forge->dropTable('departments', true);
    }

    /**
     * Membuat tabel departemen beserta relasi hierarki ke departemen induk.
     */
    private function createDepartments(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'parent_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'null'       => true,
            ],
            'code' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'head_employee_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'null'       => true,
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
        $this->forge->addKey('code', false, true, 'uq_departments_code');
        $this->forge->addForeignKey('parent_id', 'departments', 'id', '', '', 'fk_departments_parent');
        $this->forge->createTable('departments', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel pegawai dengan nomor pegawai dan PIN yang unik.
     */
    private function createEmployees(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'employee_no' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
            ],
            'pin' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
            ],
            'nik' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'null'       => true,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
            ],
            'department_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'position' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
            ],
            'join_date' => [
                'type' => 'DATE',
                'null' => true,
            ],
            'resign_date' => [
                'type' => 'DATE',
                'null' => true,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['active', 'inactive'],
                'default'    => 'active',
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
        $this->forge->addKey('employee_no', false, true, 'uq_employees_no');
        $this->forge->addKey('pin', false, true, 'uq_employees_pin');
        $this->forge->addKey('department_id', false, false, 'idx_employees_department');
        $this->forge->addForeignKey('department_id', 'departments', 'id', '', '', 'fk_employees_department');
        $this->forge->createTable('employees', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel akun pengguna beserta role dan departemennya.
     */
    private function createUsers(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'username' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'password_hash' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'role' => [
                'type'       => 'ENUM',
                'constraint' => ['admin', 'hr', 'supervisor'],
            ],
            'department_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'null'       => true,
            ],
            'is_active' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
            ],
            'last_login_at' => [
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
        $this->forge->addKey('username', false, true, 'uq_users_username');
        $this->forge->addForeignKey('department_id', 'departments', 'id', '', '', 'fk_users_department');
        $this->forge->createTable('users', false, self::TABLE_OPTIONS);
    }

    /**
     * Menambahkan foreign key kepala departemen setelah tabel pegawai ada.
     */
    private function addDepartmentHeadForeignKey(): void
    {
        $this->forge->addForeignKey('head_employee_id', 'employees', 'id', '', '', 'fk_departments_head');
        $this->forge->processIndexes('departments');
    }
}
