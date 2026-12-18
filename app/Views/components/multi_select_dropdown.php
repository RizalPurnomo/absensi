<?php

/**
 * Komponen dropdown multi-pilih dengan kotak pencarian dan checkbox.
 *
 * Seluruh teks dan atribut di-escape. Nilai checkbox dikirim langsung sebagai
 * parameter query array (`$name`) saat form disubmit.
 *
 * @var string                                    $id                ID unik elemen pemicu
 * @var string                                    $name              nama field array, misalnya `pins[]`
 * @var string                                    $placeholder       teks saat belum ada pilihan
 * @var string                                    $searchPlaceholder placeholder kotak pencarian
 * @var string                                    $emptyMessage      teks bila daftar opsi kosong
 * @var list<array{value: string, label: string}> $options           opsi dropdown
 * @var list<string>                              $selectedValues    nilai yang sedang terpilih
 */
$id                = $id ?? 'multi-select';
$name              = $name ?? 'items[]';
$placeholder       = $placeholder ?? 'Semua pilihan';
$searchPlaceholder = $searchPlaceholder ?? 'Ketik untuk mencari...';
$emptyMessage      = $emptyMessage ?? 'Belum ada data.';
$options           = $options ?? [];
$selectedValues    = array_map('strval', $selectedValues ?? []);
$selectedLookup    = array_fill_keys($selectedValues, true);

$selectedLabels = [];

foreach ($options as $option) {
    $value = (string) ($option['value'] ?? '');

    if (isset($selectedLookup[$value])) {
        $selectedLabels[] = (string) ($option['label'] ?? $value);
    }
}

$summaryText = match (count($selectedLabels)) {
    0       => $placeholder,
    1       => $selectedLabels[0],
    default => count($selectedLabels) . ' pegawai dipilih',
};
?>
<div class="app-multiselect" data-multiselect data-placeholder="<?= esc($placeholder, 'attr') ?>">
    <button
        class="form-select app-multiselect-trigger"
        id="<?= esc($id, 'attr') ?>"
        type="button"
        aria-expanded="false"
        aria-controls="<?= esc($id . '-menu', 'attr') ?>"
        data-multiselect-trigger
    ><?= esc($summaryText) ?></button>

    <div class="app-multiselect-menu" id="<?= esc($id . '-menu', 'attr') ?>" data-multiselect-menu hidden>
        <input
            class="form-control form-control-sm mb-2"
            type="search"
            placeholder="<?= esc($searchPlaceholder, 'attr') ?>"
            autocomplete="off"
            aria-label="<?= esc($searchPlaceholder, 'attr') ?>"
            data-multiselect-search
        >

        <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
            <button class="btn btn-link btn-sm p-0 text-decoration-none" type="button" data-multiselect-select-visible>
                Pilih terlihat
            </button>
            <button class="btn btn-link btn-sm p-0 text-decoration-none text-danger" type="button" data-multiselect-clear>
                Hapus pilihan
            </button>
        </div>

        <div class="app-multiselect-list">
            <?php if ($options === []): ?>
                <div class="text-body-secondary small px-1 py-2"><?= esc($emptyMessage) ?></div>
            <?php else: ?>
                <?php foreach ($options as $index => $option): ?>
                    <?php
                    $value     = (string) ($option['value'] ?? '');
                    $label     = (string) ($option['label'] ?? $value);
                    $isChecked = isset($selectedLookup[$value]);
                    $itemId    = $id . '-opt-' . $index;
                    ?>
                    <label
                        class="app-multiselect-item"
                        for="<?= esc($itemId, 'attr') ?>"
                        data-multiselect-item
                        data-label="<?= esc($label, 'attr') ?>"
                        data-search-text="<?= esc(strtolower($label . ' ' . $value), 'attr') ?>"
                    >
                        <input
                            class="form-check-input"
                            id="<?= esc($itemId, 'attr') ?>"
                            type="checkbox"
                            name="<?= esc($name, 'attr') ?>"
                            value="<?= esc($value, 'attr') ?>"
                            <?= $isChecked ? 'checked' : '' ?>
                        >
                        <span><?= esc($label) ?></span>
                    </label>
                <?php endforeach; ?>
                <div class="text-body-secondary small px-1 py-2" data-multiselect-empty hidden>
                    Tidak ada hasil yang cocok.
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
