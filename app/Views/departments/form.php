<?php

/**
 * Form tambah atau ubah departemen.
 *
 * Nilai input dipertahankan saat validasi gagal melalui helper `old()`.
 * Pilihan induk dan kepala berasal dari service; departemen yang sedang
 * diubah tidak ditampilkan sebagai pilihan induk dirinya sendiri.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-1 dan docs/UI_REPORTS.md A7.2.
 *
 * @var array<string, mixed>|null  $department baris departemen, atau null untuk tambah
 * @var bool                        $isEdit     true bila mengubah departemen
 * @var list<array<string, mixed>>  $parents    departemen yang dapat menjadi induk
 * @var list<array<string, mixed>>  $employees  pegawai yang dapat menjadi kepala
 */
$department = $department ?? null;
$isEdit     = (bool) ($isEdit ?? false);
$parents    = $parents ?? [];
$employees  = $employees ?? [];

$departmentId = $department === null ? 0 : (int) ($department['id'] ?? 0);
$action       = $isEdit
    ? site_url('departments/' . $departmentId)
    : site_url('departments');

$codeValue = (string) old('code', $department['code'] ?? '');
$nameValue = (string) old('name', $department['name'] ?? '');
$parentValue = (string) old('parent_id', $department['parent_id'] ?? '');
$headValue   = (string) old('head_employee_id', $department['head_employee_id'] ?? '');
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?><?= $isEdit ? 'Ubah Departemen' : 'Tambah Departemen' ?><?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('departments') ?>">Kembali ke daftar</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <form action="<?= esc($action, 'attr') ?>" method="post" novalidate>
                    <?= csrf_field() ?>

                    <div class="mb-3">
                        <label class="form-label" for="code">Kode</label>
                        <input
                            class="form-control font-monospace"
                            id="code"
                            name="code"
                            type="text"
                            value="<?= esc($codeValue, 'attr') ?>"
                            maxlength="20"
                            required
                            autocomplete="off"
                        >
                        <div class="form-text">Maksimal 20 karakter: huruf, angka, titik, garis bawah, atau tanda hubung.</div>
                    </div>

                    <div class="mb-3">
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

                    <div class="mb-3">
                        <label class="form-label" for="parent_id">Departemen induk</label>
                        <select class="form-select" id="parent_id" name="parent_id">
                            <option value="">— Tanpa induk (departemen puncak) —</option>
                            <?php foreach ($parents as $parent): ?>
                                <?php
                                $parentId = (int) ($parent['id'] ?? 0);

                                if ($parentId === $departmentId) {
                                    continue;
                                }
                                ?>
                                <option value="<?= esc($parentId, 'attr') ?>"<?= $parentValue === (string) $parentId ? ' selected' : '' ?>>
                                    <?= esc((string) ($parent['code'] ?? '')) ?> — <?= esc((string) ($parent['name'] ?? '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="head_employee_id">Kepala departemen</label>
                        <select class="form-select" id="head_employee_id" name="head_employee_id">
                            <option value="">— Belum ditentukan —</option>
                            <?php foreach ($employees as $employee): ?>
                                <?php $employeeId = (int) ($employee['id'] ?? 0); ?>
                                <option value="<?= esc($employeeId, 'attr') ?>"<?= $headValue === (string) $employeeId ? ' selected' : '' ?>>
                                    <?= esc((string) ($employee['name'] ?? '')) ?>
                                    (<?= esc((string) ($employee['employee_no'] ?? '')) ?>)
                                    <?php if ((string) ($employee['status'] ?? '') !== 'active'): ?>
                                        [nonaktif]
                                    <?php endif; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="d-flex gap-2">
                        <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Simpan perubahan' : 'Simpan' ?></button>
                        <a class="btn btn-outline-secondary" href="<?= site_url('departments') ?>">Batal</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
