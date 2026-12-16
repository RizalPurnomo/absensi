<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;
use RuntimeException;

/**
 * Mengisi data awal yang dibutuhkan aplikasi.
 *
 * Seeder ini idempoten: menjalankannya berulang tidak menggandakan baris.
 * Data yang diisi adalah `exception_types`, `settings`, dan satu akun admin
 * dari `ADMIN_USERNAME`/`ADMIN_PASSWORD` di `.env` (docs/DATABASE.md).
 */
final class InitialSeeder extends Seeder
{
    /**
     * Jenis izin/cuti bawaan beserta pengaruhnya pada kehadiran dan payroll.
     *
     * @var list<array<string, int|string>>
     */
    private const EXCEPTION_TYPES = [
        [
            'code'                => 'SAKIT',
            'name'                => 'Sakit',
            'counts_as_present'   => 0,
            'is_paid'             => 1,
            'requires_attachment' => 1,
            'is_active'           => 1,
        ],
        [
            'code'                => 'IZIN',
            'name'                => 'Izin',
            'counts_as_present'   => 0,
            'is_paid'             => 0,
            'requires_attachment' => 0,
            'is_active'           => 1,
        ],
        [
            'code'                => 'CUTI',
            'name'                => 'Cuti',
            'counts_as_present'   => 0,
            'is_paid'             => 1,
            'requires_attachment' => 0,
            'is_active'           => 1,
        ],
        [
            'code'                => 'DINAS',
            'name'                => 'Dinas Luar',
            'counts_as_present'   => 1,
            'is_paid'             => 1,
            'requires_attachment' => 0,
            'is_active'           => 1,
        ],
    ];

    /**
     * Pengaturan awal aplikasi (docs/DATABASE.md bagian "Seeder awal").
     *
     * @var list<array<string, string>>
     */
    private const SETTINGS = [
        [
            'setting_key'   => 'late_mode',
            'setting_value' => 'from_start',
            'description'   => 'Mode hitung terlambat: from_start atau excess_only',
        ],
        [
            'setting_key'   => 'single_punch_as_absent',
            'setting_value' => '0',
            'description'   => 'Anggap alpha bila hanya ada satu tap (0/1)',
        ],
        [
            'setting_key'   => 'alpha_grace_minutes',
            'setting_value' => '120',
            'description'   => 'Menit tenggang setelah shift berakhir sebelum berstatus ALPHA',
        ],
        [
            'setting_key'   => 'punch_dedupe_minutes',
            'setting_value' => '5',
            'description'   => 'Jendela deduplikasi tap berulang dalam menit',
        ],
        [
            'setting_key'   => 'offday_overtime_min_min',
            'setting_value' => '30',
            'description'   => 'Menit minimum lembur pada hari libur atau off',
        ],
        [
            'setting_key'   => 'offday_overtime_step_min',
            'setting_value' => '30',
            'description'   => 'Kelipatan pembulatan lembur pada hari libur atau off',
        ],
        [
            'setting_key'   => 'adms_auto_register',
            'setting_value' => '1',
            'description'   => 'Daftarkan device ADMS baru otomatis sebagai pending (0/1)',
        ],
        [
            'setting_key'   => 'employee_name_sync',
            'setting_value' => '1',
            'description'   => 'Kirim perubahan nama pegawai ke mesin aktif (0/1)',
        ],
        [
            'setting_key'   => 'company_timezone',
            'setting_value' => 'Asia/Jakarta',
            'description'   => 'Zona waktu perusahaan',
        ],
    ];

    /**
     * Menjalankan seluruh pengisian data awal.
     *
     * @throws RuntimeException bila kredensial admin belum diisi di `.env`.
     */
    public function run(): void
    {
        $now = date('Y-m-d H:i:s');

        $this->seedExceptionTypes($now);
        $this->seedSettings($now);
        $this->seedAdmin($now);
    }

    /**
     * Mengisi jenis izin/cuti bawaan tanpa menggandakan baris.
     *
     * @param string $now waktu penulisan dalam format Y-m-d H:i:s
     */
    private function seedExceptionTypes(string $now): void
    {
        foreach (self::EXCEPTION_TYPES as $type) {
            $this->upsertRow(
                'exception_types',
                ['code' => $type['code']],
                [
                    'name'                => $type['name'],
                    'counts_as_present'   => $type['counts_as_present'],
                    'is_paid'             => $type['is_paid'],
                    'requires_attachment' => $type['requires_attachment'],
                    'is_active'           => $type['is_active'],
                    'updated_at'          => $now,
                ],
                ['created_at' => $now],
            );
        }
    }

    /**
     * Mengisi pengaturan awal tanpa menggandakan baris.
     *
     * @param string $now waktu penulisan dalam format Y-m-d H:i:s
     */
    private function seedSettings(string $now): void
    {
        foreach (self::SETTINGS as $setting) {
            $this->upsertRow(
                'settings',
                ['setting_key' => $setting['setting_key']],
                [
                    'setting_value' => $setting['setting_value'],
                    'description'   => $setting['description'],
                    'updated_at'    => $now,
                ],
                [],
            );
        }
    }

    /**
     * Membuat akun admin awal dari kredensial `.env` bila belum ada.
     *
     * Password yang sudah diganti admin tidak pernah ditimpa karena akun yang
     * sudah ada dilewati.
     *
     * @param string $now waktu pembuatan dalam format Y-m-d H:i:s
     *
     * @throws RuntimeException bila `ADMIN_USERNAME` atau `ADMIN_PASSWORD` kosong.
     */
    private function seedAdmin(string $now): void
    {
        $username = trim((string) env('ADMIN_USERNAME', ''));
        $password = (string) env('ADMIN_PASSWORD', '');

        if ($username === '' || $password === '') {
            throw new RuntimeException(
                'ADMIN_USERNAME dan ADMIN_PASSWORD wajib diisi di .env sebelum menjalankan seeder.',
            );
        }

        if ($this->rowExists('users', ['username' => $username])) {
            return;
        }

        $this->db->table('users')->insert([
            'username'             => $username,
            'password_hash'        => password_hash($password, PASSWORD_DEFAULT),
            'must_change_password' => 1,
            'name'                 => 'Administrator',
            'role'                 => 'admin',
            'department_id'        => null,
            'is_active'            => 1,
            'last_login_at'        => null,
            'created_at'           => $now,
            'updated_at'           => null,
        ]);
    }

    /**
     * Menyisipkan baris baru atau memperbarui baris yang sudah ada.
     *
     * @param string               $table      nama tabel tujuan
     * @param array<string, mixed> $criteria   kolom kunci unik beserta nilainya
     * @param array<string, mixed> $values     nilai yang ditulis (termasuk saat update)
     * @param array<string, mixed> $insertOnly nilai yang hanya ditulis saat insert
     */
    private function upsertRow(string $table, array $criteria, array $values, array $insertOnly): void
    {
        if ($this->rowExists($table, $criteria)) {
            $this->db->table($table)->where($criteria)->update($values);

            return;
        }

        $this->db->table($table)->insert($criteria + $values + $insertOnly);
    }

    /**
     * Memeriksa apakah baris dengan kriteria tertentu sudah ada.
     *
     * @param string               $table    nama tabel tujuan
     * @param array<string, mixed> $criteria kolom kunci beserta nilainya
     *
     * @return bool true bila baris ditemukan
     */
    private function rowExists(string $table, array $criteria): bool
    {
        return $this->db->table($table)->where($criteria)->countAllResults() > 0;
    }
}
