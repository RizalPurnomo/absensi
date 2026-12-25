<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Menambah warna dan hari default pada tabel `shifts`.
 *
 * Warna dipakai sebagai penanda visual shift pada grid jadwal, sedangkan hari
 * default menyimpan hari kerja mingguan (digit ISO-8601 1–7) untuk pengisian
 * jadwal massal pada sel yang masih kosong.
 *
 * Aturan bisnis: docs/TASKS.md T-038 dan docs/DECISIONS.md.
 */
final class AddShiftColorAndDefaultDays extends Migration
{
    /** Warna bawaan bila pengguna tidak memilih warna. */
    private const DEFAULT_COLOR = '#0d6efd';

    /**
     * Menambah kolom `color` dan `default_days` pada tabel shift.
     */
    public function up(): void
    {
        $this->forge->addColumn('shifts', [
            'color' => [
                'type'       => 'VARCHAR',
                'constraint' => 7,
                'null'       => true,
                'default'    => self::DEFAULT_COLOR,
                'after'      => 'name',
            ],
            'default_days' => [
                'type'       => 'VARCHAR',
                'constraint' => 7,
                'null'       => true,
                'after'      => 'color',
            ],
        ]);
    }

    /**
     * Menghapus kedua kolom dengan urutan terbalik saat rollback.
     */
    public function down(): void
    {
        $this->forge->dropColumn('shifts', ['default_days', 'color']);
    }
}
