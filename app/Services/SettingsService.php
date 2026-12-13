<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Audit\AuditActor;
use App\Domain\Setting\SettingCatalog;
use App\Domain\Setting\SettingDefinition;
use App\Domain\Setting\SettingInputType;
use App\Repositories\SettingRepository;
use DateTimeImmutable;

/**
 * Mengelola pembacaan dan perubahan pengaturan aplikasi pada halaman Settings.
 *
 * Layer: Service. Menyusun metadata form dari `SettingCatalog`, membangun
 * aturan validasi CodeIgniter, lalu menyimpan hanya nilai yang berubah beserta
 * jejak audit per kunci. Perubahan langsung dipakai kalkulasi berikutnya
 * karena `PolicyFactory` membaca ulang tabel `settings` setiap proses baru.
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6 dan docs/TASKS.md T-028.
 */
final class SettingsService
{
    /** Format waktu kolom `settings.updated_at`. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** Nama entity pada tabel `audit_logs`. */
    private const AUDIT_ENTITY = 'settings';

    /** Nama aksi audit untuk perubahan pengaturan. */
    private const AUDIT_ACTION = 'settings_update';

    /**
     * @param SettingRepository $repository akses data tabel `settings`
     * @param AuditService      $audit      pencatat jejak audit perubahan
     */
    public function __construct(
        private readonly SettingRepository $repository,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * Menyusun daftar pengaturan beserta nilai saat ini untuk form Settings.
     *
     * Deskripsi dari database dipakai bila tersedia; bila kosong, keterangan
     * katalog menjadi fallback agar form tetap informatif.
     *
     * @return list<array{definition: SettingDefinition, value: string, description: string}>
     *         definisi, nilai tersimpan, dan deskripsi tiap pengaturan
     */
    public function items(): array
    {
        $stored = $this->repository->allWithDescription();

        return array_map(
            static function (SettingDefinition $definition) use ($stored): array {
                $row         = $stored[$definition->key] ?? null;
                $description = $row === null ? '' : trim((string) $row['description']);

                return [
                    'definition'  => $definition,
                    'value'       => $row === null ? '' : $row['setting_value'],
                    'description' => $description === '' ? $definition->help : $description,
                ];
            },
            SettingCatalog::definitions(),
        );
    }

    /**
     * Membangun aturan validasi CodeIgniter untuk seluruh pengaturan.
     *
     * Aturan diturunkan dari jenis input dan pilihan pada katalog sehingga
     * nilai seperti `late_mode` hanya menerima `from_start` atau
     * `excess_only`.
     *
     * @return array<string, string> peta nama field ke aturan validasi CI4
     */
    public function rules(): array
    {
        $rules = [];

        foreach (SettingCatalog::definitions() as $definition) {
            $rules[$definition->key] = match ($definition->type) {
                SettingInputType::Select   => 'required|in_list[' . implode(',', array_keys($definition->options)) . ']',
                SettingInputType::Toggle   => 'required|in_list[0,1]',
                SettingInputType::Number   => 'required|is_natural',
                SettingInputType::Timezone => 'required|max_length[64]|timezone',
                SettingInputType::Text     => 'required|max_length[255]',
            };
        }

        return $rules;
    }

    /**
     * Menyimpan perubahan pengaturan yang nilainya berbeda dari database.
     *
     * Hanya kunci yang terdaftar di katalog yang diproses. Setiap nilai yang
     * berubah ditulis dengan `updated_at` baru dan dicatat sebagai
     * `settings_update` dengan nilai lama/baru. Nilai yang sama tidak
     * menghasilkan baris audit.
     *
     * @param array<string, mixed> $input data form yang sudah lolos validasi
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return void
     *
     * Contoh: `late_mode` berubah dari `from_start` ke `excess_only` =>
     * satu baris audit `settings_update` untuk entity `settings`.
     */
    public function update(
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): void {
        $stored  = $this->repository->allWithDescription();
        $changes = [];

        foreach (SettingCatalog::definitions() as $definition) {
            if (! array_key_exists($definition->key, $input)) {
                continue;
            }

            $raw      = $input[$definition->key];
            $newValue = is_scalar($raw) ? trim((string) $raw) : '';
            $oldValue = $stored[$definition->key]['setting_value'] ?? '';

            if ($oldValue === $newValue) {
                continue;
            }

            $changes[$definition->key] = [
                'old' => $oldValue,
                'new' => $newValue,
            ];
        }

        if ($changes === []) {
            return;
        }

        $this->repository->saveValues(
            array_map(static fn (array $change): string => $change['new'], $changes),
            $now->format(self::DATETIME_FORMAT),
        );

        $actor = $actor ?? AuditActor::system();

        foreach ($changes as $key => $change) {
            $this->audit->record(
                $actor->userId,
                self::AUDIT_ACTION,
                self::AUDIT_ENTITY,
                $key,
                ['value' => $change['old']],
                ['value' => $change['new']],
                $actor->ipAddress,
                $now,
            );
        }
    }
}
