<?php

/**
 * Halaman pengaturan aplikasi.
 *
 * Menampilkan seluruh kunci `settings` yang dikenal katalog dalam kelompok
 * kebijakan kehadiran dan perangkat. Nilai input dipertahankan saat validasi
 * gagal melalui helper `old()`. Checkbox memakai input tersembunyi bernilai 0
 * sehingga status tidak terkirim dianggap nonaktif.
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6 dan docs/UI_REPORTS.md bagian 7.2.
 *
 * @var list<array{definition: \App\Domain\Setting\SettingDefinition, value: string, description: string}> $items
 */
$items = $items ?? [];

$grouped = [];

foreach ($items as $item) {
    $grouped[$item['definition']->group][] = $item;
}

$timezoneSuggestions = [
    'Asia/Jakarta',
    'Asia/Makassar',
    'Asia/Jayapura',
    'UTC',
];
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Pengaturan<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-xl-10">
        <div class="alert alert-info" role="alert">
            Perubahan berlaku pada perhitungan ulang berikutnya. Baris kehadiran pada periode yang
            sudah dikunci tidak ikut berubah.
        </div>

        <form action="<?= esc(site_url('settings'), 'attr') ?>" method="post" novalidate>
            <?= csrf_field() ?>

            <?php foreach ($grouped as $group => $groupItems): ?>
                <div class="card shadow-sm mb-3">
                    <div class="card-header fw-semibold"><?= esc((string) $group) ?></div>
                    <div class="card-body p-4">
                        <div class="row g-4">
                            <?php foreach ($groupItems as $item): ?>
                                <?php
                                $definition  = $item['definition'];
                                $fieldId     = 'setting-' . $definition->key;
                                $helpId      = 'help-' . $definition->key;
                                $value       = (string) old($definition->key, $item['value']);
                                $description = (string) $item['description'];
                                ?>
                                <div class="col-md-6">
                                    <?php if ($definition->type === \App\Domain\Setting\SettingInputType::Toggle): ?>
                                        <input name="<?= esc($definition->key, 'attr') ?>" type="hidden" value="0">
                                        <div class="form-check form-switch mt-md-4 pt-md-2">
                                            <input
                                                class="form-check-input"
                                                id="<?= esc($fieldId, 'attr') ?>"
                                                name="<?= esc($definition->key, 'attr') ?>"
                                                type="checkbox"
                                                role="switch"
                                                value="1"
                                                aria-describedby="<?= esc($helpId, 'attr') ?>"
                                                <?= $value === '1' ? 'checked' : '' ?>
                                            >
                                            <label class="form-check-label fw-semibold" for="<?= esc($fieldId, 'attr') ?>">
                                                <?= esc($definition->label) ?>
                                            </label>
                                        </div>
                                    <?php else: ?>
                                        <label class="form-label fw-semibold" for="<?= esc($fieldId, 'attr') ?>">
                                            <?= esc($definition->label) ?>
                                        </label>

                                        <?php if ($definition->type === \App\Domain\Setting\SettingInputType::Select): ?>
                                            <select
                                                class="form-select"
                                                id="<?= esc($fieldId, 'attr') ?>"
                                                name="<?= esc($definition->key, 'attr') ?>"
                                                aria-describedby="<?= esc($helpId, 'attr') ?>"
                                                required
                                            >
                                                <?php foreach ($definition->options as $optionValue => $optionLabel): ?>
                                                    <option
                                                        value="<?= esc($optionValue, 'attr') ?>"
                                                        <?= $value === $optionValue ? 'selected' : '' ?>
                                                    ><?= esc($optionLabel) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php elseif ($definition->type === \App\Domain\Setting\SettingInputType::Number): ?>
                                            <input
                                                class="form-control"
                                                id="<?= esc($fieldId, 'attr') ?>"
                                                name="<?= esc($definition->key, 'attr') ?>"
                                                type="number"
                                                min="<?= esc((string) $definition->min, 'attr') ?>"
                                                step="1"
                                                value="<?= esc($value, 'attr') ?>"
                                                aria-describedby="<?= esc($helpId, 'attr') ?>"
                                                required
                                            >
                                        <?php else: ?>
                                            <input
                                                class="form-control"
                                                id="<?= esc($fieldId, 'attr') ?>"
                                                name="<?= esc($definition->key, 'attr') ?>"
                                                type="text"
                                                value="<?= esc($value, 'attr') ?>"
                                                maxlength="64"
                                                aria-describedby="<?= esc($helpId, 'attr') ?>"
                                                <?= $definition->type === \App\Domain\Setting\SettingInputType::Timezone
                                                    ? 'list="timezone-suggestions"'
                                                    : '' ?>
                                                required
                                            >
                                        <?php endif; ?>
                                    <?php endif; ?>

                                    <div class="form-text mt-2" id="<?= esc($helpId, 'attr') ?>">
                                        <?= esc($description) ?>
                                        <span class="d-block mt-1">
                                            <code><?= esc($definition->key) ?></code>
                                        </span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>

            <datalist id="timezone-suggestions">
                <?php foreach ($timezoneSuggestions as $timezone): ?>
                    <option value="<?= esc($timezone, 'attr') ?>"></option>
                <?php endforeach; ?>
            </datalist>

            <div class="d-flex gap-2">
                <button class="btn btn-primary" type="submit">Simpan pengaturan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('/') ?>">Batal</a>
            </div>
        </form>
    </div>
</div>
<?= $this->endSection() ?>
