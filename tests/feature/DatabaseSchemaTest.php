<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * Memverifikasi unique key pada skema database (acceptance criteria T-002).
 *
 * @internal
 */
final class DatabaseSchemaTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support
     * sehingga tanpa ini migration aplikasi tidak ikut dijalankan.
     *
     * @var string
     */
    protected $namespace = 'App';

    /**
     * Menyiapkan data induk minimal sebelum setiap pengujian.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->insertReferenceData();
    }

    /**
     * Memastikan raw_logs menolak duplikat (device_id, pin, punch_time).
     *
     * Contoh: tap yang sama dikirim dua kali hanya tersimpan satu baris.
     */
    public function testRawLogsRejectsDuplicatePunches(): void
    {
        $punch = [
            'device_id'   => 1,
            'pin'         => '1001',
            'punch_time'  => '2026-12-01 08:00:00',
            'raw_line'    => '1001 2026-12-01 08:00:00',
            'received_at' => '2026-12-01 08:00:05',
        ];

        $this->db->table('raw_logs')->insert($punch);

        $this->expectException(DatabaseException::class);
        $this->db->table('raw_logs')->insert($punch);
    }

    /**
     * Memastikan schedules menolak duplikat (employee_id, work_date).
     *
     * Contoh: satu pegawai hanya boleh punya satu jadwal per tanggal.
     */
    public function testSchedulesRejectDuplicateEmployeeDate(): void
    {
        $schedule = [
            'employee_id' => 1,
            'work_date'   => '2026-12-01',
            'shift_id'    => 1,
            'created_at'  => '2026-12-01 00:00:00',
        ];

        $this->db->table('schedules')->insert($schedule);

        $this->expectException(DatabaseException::class);
        $this->db->table('schedules')->insert($schedule);
    }

    /**
     * Mengisi departemen, pegawai, device, dan shift yang dipakai kedua tes.
     */
    private function insertReferenceData(): void
    {
        $now = '2026-12-01 00:00:00';

        $this->db->table('departments')->insert([
            'id'         => 1,
            'parent_id'  => null,
            'code'       => 'OPS',
            'name'       => 'Operasional',
            'created_at' => $now,
        ]);

        $this->db->table('employees')->insert([
            'id'            => 1,
            'employee_no'   => 'E001',
            'pin'           => '1001',
            'name'          => 'Pegawai Uji',
            'department_id' => 1,
            'status'        => 'active',
            'created_at'    => $now,
        ]);

        $this->db->table('devices')->insert([
            'id'            => 1,
            'serial_number' => 'SN-TEST-001',
            'name'          => 'Mesin Uji',
            'created_at'    => $now,
        ]);

        $this->db->table('shifts')->insert([
            'id'         => 1,
            'code'       => 'PAGI',
            'name'       => 'Pagi',
            'start_time' => '08:00:00',
            'end_time'   => '17:00:00',
            'created_at' => $now,
        ]);
    }
}
