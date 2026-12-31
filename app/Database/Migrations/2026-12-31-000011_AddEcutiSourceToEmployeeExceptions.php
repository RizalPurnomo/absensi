<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Menambah penanda sumber dan ID eksternal pada `employee_exceptions` (T-045).
 *
 * Kolom `source` menandai baris yang berasal dari aplikasi ecuti, sedangkan
 * pasangan unik `(source, external_id)` menjadi kunci idempotensi pengiriman
 * ulang cuti. Baris buatan web membiarkan keduanya NULL; MySQL mengizinkan
 * beberapa NULL pada indeks unik.
 *
 * Aturan bisnis: docs/API.md bagian 4 dan docs/DATABASE.md.
 */
final class AddEcutiSourceToEmployeeExceptions extends Migration
{
    /** Nama indeks unik pasangan sumber dan ID eksternal. */
    private const UNIQUE_KEY = 'uq_exceptions_source_external';

    /**
     * Menambah kolom `source`, `external_id`, dan indeks uniknya.
     */
    public function up(): void
    {
        $this->forge->addColumn('employee_exceptions', [
            'source' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'null'       => true,
                'default'    => null,
                'after'      => 'reason',
            ],
            'external_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
                'default'    => null,
                'after'      => 'source',
            ],
        ]);

        $this->forge->addKey(['source', 'external_id'], false, true, self::UNIQUE_KEY);
        $this->forge->processIndexes('employee_exceptions');
    }

    /**
     * Menghapus indeks unik lalu kedua kolom saat rollback.
     */
    public function down(): void
    {
        $this->forge->dropKey('employee_exceptions', self::UNIQUE_KEY, false);
        $this->forge->dropColumn('employee_exceptions', ['external_id', 'source']);
    }
}
