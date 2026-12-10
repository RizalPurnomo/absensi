<?php

/**
 * Form tambah atau ubah master jenis exception.
 *
 * Nilai input dipertahankan saat validasi gagal melalui helper `old()`.
 * Checkbox memakai input tersembunyi bernilai 0 sehingga status tidak terkirim
 * dianggap tidak dicentang.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5 dan docs/UI_REPORTS.md bagian 7.2.
 *
 * @var array<string, mixed>|null $type   baris jenis exception, atau null untuk tambah
 * @var bool                      $isEdit true bila mengubah jenis exception
 */
$type   = $type ?? null;
$isEdit = (bool) ($isEdit ?? false);

$typeId = $type === null ? 0 : (int) ($type['id'] ?? 0);
$action = $isEdit
    ? site_url('exceptions/types/' . $typeId)
    : site_url('exceptions/types');

$codeValue       = (string) old('code', $type['code'] ?? '');
$nameValue       = (string) old('name', $type['name'] ?? '');
$countsValue     = (string) old('counts_as_present', $type['counts_as_present'] ?? '0');
$paidValue       = (string) old('is_paid', $type['is_paid'] ?? '1');
$attachmentValue = (string) old('requires_attachment', $type['requires_attachment'] ?? '0');
$activeValue     = (string) old('is_active', $type['is_active'] ?? '1');

$isChecked = static fn (string $value): bool => $value === '1';
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?><?= $isEdit ? 'Ubah Jenis Exception' : 'Tambah Jenis Exception' ?><?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('exceptions/types') ?>">Kembali ke daftar</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <form action="<?= esc($action, 'attr') ?>" method="post" novalidate>
                    <?= csrf_field() ?>

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label" for="code">Kode</label>
                            <input
                                class="form-control font-monospace"
                                id="code"
                                name="code"
                                type="text"
                                value="<?= esc($codeValue, 'attr') ?>"
                                maxlength="20"
                                required
                            >
                        </div>
                        <div class="col-md-8">
                            <label class="form-label" for="name">Nama</label>
                            <input
                                class="form-control"
                                id="name"
                                name="name"
                                type="text"
                                value="<?= esc($nameValue, 'attr') ?>"
                                maxlength="100"
                                required
                            >
                        </div>

                        <div class="col-12">
                            <input name="counts_as_present" type="hidden" value="0">
                            <div class="form-check">
                                <input
                                    class="form-check-input"
                                    id="counts_as_present"
                                    name="counts_as_present"
                                    type="checkbox"
                                    value="1"
                                    <?= $isChecked($countsValue) ? 'checked' : '' ?>
                                >
                                <label class="form-check-label" for="counts_as_present">
                                    Dihitung sebagai hadir (misalnya dinas luar)
                                </label>
                            </div>
                        </div>

                        <div class="col-12">
                            <input name="is_paid" type="hidden" value="0">
                            <div class="form-check">
                                <input
                                    class="form-check-input"
                                    id="is_paid"
                                    name="is_paid"
                                    type="checkbox"
                                    value="1"
                                    <?= $isChecked($paidValue) ? 'checked' : '' ?>
                                >
                                <label class="form-check-label" for="is_paid">Tetap dibayar</label>
                            </div>
                        </div>

                        <div class="col-12">
                            <input name="requires_attachment" type="hidden" value="0">
                            <div class="form-check">
                                <input
                                    class="form-check-input"
                                    id="requires_attachment"
                                    name="requires_attachment"
                                    type="checkbox"
                                    value="1"
                                    <?= $isChecked($attachmentValue) ? 'checked' : '' ?>
                                >
                                <label class="form-check-label" for="requires_attachment">
                                    Wajib melampirkan dokumen
                                </label>
                            </div>
                        </div>

                        <div class="col-12">
                            <input name="is_active" type="hidden" value="0">
                            <div class="form-check">
                                <input
                                    class="form-check-input"
                                    id="is_active"
                                    name="is_active"
                                    type="checkbox"
                                    value="1"
                                    <?= $isChecked($activeValue) ? 'checked' : '' ?>
                                >
                                <label class="form-check-label" for="is_active">Aktif</label>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex gap-2 mt-4">
                        <button class="btn btn-primary" type="submit">
                            <?= $isEdit ? 'Simpan perubahan' : 'Tambah jenis' ?>
                        </button>
                        <a class="btn btn-outline-secondary" href="<?= site_url('exceptions/types') ?>">Batal</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
