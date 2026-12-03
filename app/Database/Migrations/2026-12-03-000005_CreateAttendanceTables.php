<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Membuat tabel hasil kalkulasi: attendance_daily, calculation_queue,
 * calculation_runs, dan payroll_periods.
 *
 * `attendance_daily` memakai unique key (employee_id, work_date) dan
 * menyimpan snapshot jam shift agar histori tidak berubah saat shift diedit.
 */
final class CreateAttendanceTables extends Migration
{
    /**
     * Opsi tabel; charset dan collation diambil dari koneksi (utf8mb4).
     *
     * @var array<string, string>
     */
    private const TABLE_OPTIONS = ['ENGINE' => 'InnoDB'];

    /**
     * Membuat seluruh tabel hasil kalkulasi dan pendukungnya.
     */
    public function up(): void
    {
        $this->createAttendanceDaily();
        $this->createCalculationQueue();
        $this->createCalculationRuns();
        $this->createPayrollPeriods();
    }

    /**
     * Menghapus tabel dengan urutan terbalik agar foreign key tidak konflik.
     */
    public function down(): void
    {
        $this->forge->dropTable('payroll_periods', true);
        $this->forge->dropTable('calculation_runs', true);
        $this->forge->dropTable('calculation_queue', true);
        $this->forge->dropTable('attendance_daily', true);
    }

    /**
     * Membuat tabel rekap kehadiran harian per pegawai.
     */
    private function createAttendanceDaily(): void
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
            'shift_start' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'shift_end' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'first_in' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'last_out' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'punch_count' => [
                'type'       => 'TINYINT',
                'constraint' => 3,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['HADIR', 'ALPHA', 'INCOMPLETE', 'LIBUR', 'OFF', 'EXCEPTION', 'PENDING'],
            ],
            'exception_type_id' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'null'       => true,
            ],
            'late_minutes' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'early_leave_minutes' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'work_minutes' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'overtime_minutes' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'is_manual_override' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
            ],
            'manual_note' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'is_locked' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
            ],
            'calculated_at' => [
                'type' => 'DATETIME',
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
        $this->forge->addKey(['employee_id', 'work_date'], false, true, 'uq_attendance_employee_date');
        $this->forge->addKey(['work_date', 'status'], false, false, 'idx_attendance_date_status');
        $this->forge->addForeignKey('employee_id', 'employees', 'id', '', '', 'fk_attendance_employee');
        $this->forge->addForeignKey('shift_id', 'shifts', 'id', '', '', 'fk_attendance_shift');
        $this->forge->addForeignKey(
            'exception_type_id',
            'exception_types',
            'id',
            '',
            '',
            'fk_attendance_exception',
        );
        $this->forge->createTable('attendance_daily', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel antrian pasangan pegawai-tanggal yang perlu dihitung ulang.
     */
    private function createCalculationQueue(): void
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
            'reason' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['employee_id', 'work_date'], false, true, 'uq_queue_employee_date');
        $this->forge->addForeignKey('employee_id', 'employees', 'id', '', '', 'fk_queue_employee');
        $this->forge->createTable('calculation_queue', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel audit eksekusi kalkulasi manual maupun terjadwal.
     */
    private function createCalculationRuns(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'period_start' => [
                'type' => 'DATE',
            ],
            'period_end' => [
                'type' => 'DATE',
            ],
            'triggered_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['running', 'success', 'failed'],
                'default'    => 'running',
            ],
            'stats_json' => [
                'type' => 'JSON',
                'null' => true,
            ],
            'started_at' => [
                'type' => 'DATETIME',
            ],
            'finished_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('calculation_runs', false, self::TABLE_OPTIONS);
    }

    /**
     * Membuat tabel periode payroll beserta status pengunciannya.
     */
    private function createPayrollPeriods(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'period_start' => [
                'type' => 'DATE',
            ],
            'period_end' => [
                'type' => 'DATE',
            ],
            'locked_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'locked_by' => [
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
        $this->forge->addKey(['period_start', 'period_end'], false, true, 'uq_payroll_period');
        $this->forge->addForeignKey('locked_by', 'users', 'id', '', '', 'fk_payroll_locked_by');
        $this->forge->createTable('payroll_periods', false, self::TABLE_OPTIONS);
    }
}
