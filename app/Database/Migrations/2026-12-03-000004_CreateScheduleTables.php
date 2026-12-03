<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Membuat tabel jadwal: schedules, schedule_patterns, dan
 * schedule_pattern_days.
 *
 * `schedules` menyimpan hasil akhir per pegawai per hari dan memakai unique
 * key (employee_id, work_date) sesuai docs/DATABASE.md.
 */
final class CreateScheduleTables extends Migration
{
    /**
     * Opsi tabel; charset dan collation diambil dari koneksi (utf8mb4).
     *
     * @var array<string, string>
     */
    private const TABLE_OPTIONS = ['ENGINE' => 'InnoDB'];

    /**
     * Membuat seluruh tabel jadwal.
     */
    public function up(): void
    {
        $this->createSchedules();
        $this->createSchedulePatterns();
        $this->createSchedulePatternDays();
    }

    /**
     * Menghapus tabel dengan urutan terbalik agar foreign key tidak konflik.
     */
    public function down(): void
    {
        $this->forge->dropTable('schedule_pattern_days', true);
        $this->forge->dropTable('schedule_patterns', true);
        $this->forge->dropTable('schedules', true);
    }

    /**
     * Membuat tabel jadwal harian pegawai.
     */
    private function createSchedules(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'employee_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'work_date' => [
                'type' => 'DATE',
            ],
            'shift_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'null'       => true,
            ],
            'override_holiday' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
            ],
            'source' => [
                'type'       => 'ENUM',
                'constraint' => ['manual', 'pattern', 'import'],
                'default'    => 'manual',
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
        $this->forge->addKey(['employee_id', 'work_date'], false, true, 'uq_schedules_employee_date');
        $this->forge->addKey('work_date', false, false, 'idx_schedules_date');
        $this->forge->addForeignKey('employee_id', 'employees', 'id', '', '', 'fk_schedules_employee');
        $this->forge->addForeignKey('shift_id', 'shifts', 'id', '', '', 'fk_schedules_shift');
        $this->forge->createTable('schedules', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel pola jadwal mingguan atau rotasi.
     */
    private function createSchedulePatterns(): void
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
            'effective_from' => [
                'type' => 'DATE',
            ],
            'effective_to' => [
                'type' => 'DATE',
                'null' => true,
            ],
            'cycle_days' => [
                'type'       => 'TINYINT',
                'constraint' => 3,
                'unsigned'   => true,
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
        $this->forge->addForeignKey('employee_id', 'employees', 'id', '', '', 'fk_patterns_employee');
        $this->forge->createTable('schedule_patterns', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel komposisi hari pada setiap pola jadwal.
     */
    private function createSchedulePatternDays(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'pattern_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'day_index' => [
                'type'       => 'TINYINT',
                'constraint' => 3,
                'unsigned'   => true,
            ],
            'shift_id' => [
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
        $this->forge->addKey(['pattern_id', 'day_index'], false, true, 'uq_pattern_day');
        $this->forge->addForeignKey(
            'pattern_id',
            'schedule_patterns',
            'id',
            '',
            'CASCADE',
            'fk_pattern_days_pattern',
        );
        $this->forge->addForeignKey('shift_id', 'shifts', 'id', '', '', 'fk_pattern_days_shift');
        $this->forge->createTable('schedule_pattern_days', false, self::TABLE_OPTIONS);
    }
}
