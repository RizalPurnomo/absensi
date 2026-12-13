<?php

declare(strict_types=1);

namespace App\Domain\Setting;

/**
 * Metadata satu pengaturan yang dapat diubah dari halaman Settings.
 *
 * Layer: Domain. Menyimpan label, kelompok tampilan, jenis input, dan pilihan
 * nilai yang sah. Aturan validasi diturunkan dari metadata ini oleh
 * `SettingsService`, sehingga controller dan view tidak perlu menduplikasi
 * daftar nilai yang diperbolehkan.
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6 dan docs/TASKS.md T-028.
 */
final readonly class SettingDefinition
{
    /**
     * @param string                $key     nama kolom `settings.setting_key`
     * @param string                $label   label tampilan pada form
     * @param string                $group   nama kelompok kartu form
     * @param SettingInputType      $type    jenis kendali input
     * @param string                $help    keterangan singkat bila deskripsi database kosong
     * @param array<string, string> $options peta nilai ke label, khusus input pilihan
     * @param int                   $min     batas bawah input angka
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $group,
        public SettingInputType $type,
        public string $help,
        public array $options = [],
        public int $min = 0,
    ) {
    }
}
