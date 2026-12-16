<?php

declare(strict_types=1);

namespace App\Domain\Setting;

/**
 * Katalog pengaturan yang dikenal aplikasi beserta metadata form-nya.
 *
 * Layer: Domain. Urutan definisi menentukan urutan tampilan pada halaman
 * Settings. Hanya kunci yang terdaftar di sini yang dapat diubah; kunci asing
 * tidak pernah ditulis dari form agar tabel `settings` tidak dapat diisi
 * sembarang nilai lewat request.
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6 dan docs/DATABASE.md bagian seeder.
 */
final class SettingCatalog
{
    /** Kelompok pengaturan yang memengaruhi kalkulasi kehadiran dan payroll. */
    public const GROUP_ATTENDANCE = 'Kebijakan Kehadiran';

    /** Kelompok pengaturan integrasi perangkat dan zona waktu. */
    public const GROUP_DEVICE = 'Perangkat dan Zona Waktu';

    /**
     * Mengambil seluruh definisi pengaturan sesuai urutan tampilan.
     *
     * @return list<SettingDefinition> definisi pengaturan yang dapat diubah
     */
    public static function definitions(): array
    {
        return [
            new SettingDefinition(
                key: 'late_mode',
                label: 'Mode hitung terlambat',
                group: self::GROUP_ATTENDANCE,
                type: SettingInputType::Select,
                help: 'from_start menghitung seluruh menit sejak jam masuk; excess_only hanya menghitung kelebihan setelah toleransi.',
                options: [
                    'from_start'  => 'Dari jam masuk (from_start)',
                    'excess_only' => 'Hanya kelebihan setelah toleransi (excess_only)',
                ],
            ),
            new SettingDefinition(
                key: 'single_punch_as_absent',
                label: 'Satu tap dianggap alpha',
                group: self::GROUP_ATTENDANCE,
                type: SettingInputType::Toggle,
                help: 'Nonaktif berarti satu tap dalam sehari berstatus INCOMPLETE dan perlu koreksi.',
            ),
            new SettingDefinition(
                key: 'alpha_grace_minutes',
                label: 'Tenggang alpha (menit)',
                group: self::GROUP_ATTENDANCE,
                type: SettingInputType::Number,
                help: 'Menit setelah jam pulang shift sebelum pegawai tanpa tap berstatus ALPHA.',
            ),
            new SettingDefinition(
                key: 'punch_dedupe_minutes',
                label: 'Jarak deduplikasi tap (menit)',
                group: self::GROUP_ATTENDANCE,
                type: SettingInputType::Number,
                help: 'Tap berulang dalam jarak ini dianggap satu tap.',
            ),
            new SettingDefinition(
                key: 'offday_overtime_min_min',
                label: 'Lembur hari libur minimum (menit)',
                group: self::GROUP_ATTENDANCE,
                type: SettingInputType::Number,
                help: 'Lembur pada hari libur atau off di bawah nilai ini dianggap nol.',
            ),
            new SettingDefinition(
                key: 'offday_overtime_step_min',
                label: 'Kelipatan lembur hari libur (menit)',
                group: self::GROUP_ATTENDANCE,
                type: SettingInputType::Number,
                help: 'Lembur hari libur dibulatkan ke bawah ke kelipatan ini; 0 berarti tanpa pembulatan.',
            ),
            new SettingDefinition(
                key: 'adms_auto_register',
                label: 'Auto-register device ADMS',
                group: self::GROUP_DEVICE,
                type: SettingInputType::Toggle,
                help: 'Aktif berarti mesin baru dengan serial valid didaftarkan otomatis berstatus pending.',
            ),
            new SettingDefinition(
                key: 'employee_name_sync',
                label: 'Sinkron nama pegawai ke mesin',
                group: self::GROUP_DEVICE,
                type: SettingInputType::Toggle,
                help: 'Aktif berarti perubahan nama pegawai otomatis mengirim DATA UPDATE USERINFO ke device aktif yang memiliki PIN tersebut.',
            ),
            new SettingDefinition(
                key: 'company_timezone',
                label: 'Zona waktu perusahaan',
                group: self::GROUP_DEVICE,
                type: SettingInputType::Timezone,
                help: 'Nama zona waktu PHP yang sah, misalnya Asia/Jakarta atau Asia/Makassar.',
            ),
        ];
    }

    /**
     * Mencari definisi berdasarkan kunci pengaturan.
     *
     * @param string $key nama kolom `settings.setting_key`
     *
     * @return SettingDefinition|null definisi yang cocok, atau null bila asing
     */
    public static function find(string $key): ?SettingDefinition
    {
        foreach (self::definitions() as $definition) {
            if ($definition->key === $key) {
                return $definition;
            }
        }

        return null;
    }
}
