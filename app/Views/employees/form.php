<?php

/**
 * Form tambah atau ubah pegawai.
 *
 * Nilai input dipertahankan saat validasi gagal melalui helper `old()`.
 * Status aktif tidak diubah dari form ini; gunakan aksi Nonaktifkan/Aktifkan
 * pada daftar pegawai agar perubahan status memiliki konfirmasi eksplisit.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-2 dan docs/UI_REPORTS.md A7.2.
 *
 * @var array<string, mixed>|null  $employee    baris pegawai, atau null untuk tambah
 * @var bool                        $isEdit      true bila mengubah pegawai
 * @var list<array<string, mixed>>  $departments pilihan departemen
 */
$employee    = $employee ?? null;
$isEdit      = (bool) ($isEdit ?? false);
$departments = $departments ?? [];

$employeeId = $employee === null ? 0 : (int) ($employee['id'] ?? 0);
$action     = $isEdit
    ? site_url('employees/' . $employeeId)
    : site_url('employees');
$status     = (string) ($employee['status'] ?? 'active');

$employeeNoValue = (string) old('employee_no', $employee['employee_no'] ?? '');
$pinValue        = (string) old('pin', $employee['pin'] ?? '');
$nikValue        = (string) old('nik', $employee['nik'] ?? '');
$nameValue       = (string) old('name', $employee['name'] ?? '');
$deviceNameValue = (string) old('device_name', $employee['device_name'] ?? '');
$departmentValue = (string) old('department_id', $employee['department_id'] ?? '');
$positionValue   = (string) old('position', $employee['position'] ?? '');
$joinValue       = (string) old('join_date', $employee['join_date'] ?? '');
$resignValue     = (string) old('resign_date', $employee['resign_date'] ?? '');
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?><?= $isEdit ? 'Ubah Pegawai' : 'Tambah Pegawai' ?><?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('employees') ?>">Kembali ke daftar</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-xl-9">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <?php if ($isEdit): ?>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                        <span class="text-body-secondary small">Status saat ini:</span>
                        <?php if ($status === 'active'): ?>
                            <span class="badge text-bg-success">Aktif</span>
                        <?php else: ?>
                            <span class="badge text-bg-secondary">Nonaktif</span>
                        <?php endif; ?>
                        <span class="text-body-secondary small">Ubah status lewat aksi pada daftar pegawai.</span>
                    </div>
                <?php endif; ?>

                <form action="<?= esc($action, 'attr') ?>" method="post" novalidate>
                    <?= csrf_field() ?>

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label" for="employee_no">Nomor pegawai</label>
                            <input
                                class="form-control font-monospace"
                                id="employee_no"
                                name="employee_no"
                                type="text"
                                value="<?= esc($employeeNoValue, 'attr') ?>"
                                maxlength="30"
                                required
                                autocomplete="off"
                            >
                        </div>

                        <div class="col-md-4">
                            <label class="form-label" for="pin">PIN mesin</label>
                            <input
                                class="form-control font-monospace"
                                id="pin"
                                name="pin"
                                type="text"
                                value="<?= esc($pinValue, 'attr') ?>"
                                maxlength="20"
                                pattern="[A-Za-z0-9_-]{1,20}"
                                required
                                autocomplete="off"
                            >
                            <div class="form-text">Huruf, angka, garis bawah, atau tanda hubung.</div>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label" for="nik">NIK</label>
                            <input
                                class="form-control"
                                id="nik"
                                name="nik"
                                type="text"
                                value="<?= esc($nikValue, 'attr') ?>"
                                maxlength="20"
                            >
                        </div>

                        <div class="col-md-8">
                            <label class="form-label" for="name">Nama lengkap</label>
                            <input
                                class="form-control"
                                id="name"
                                name="name"
                                type="text"
                                value="<?= esc($nameValue, 'attr') ?>"
                                maxlength="150"
                                required
                            >
                        </div>

                        <div class="col-md-4">
                            <label class="form-label" for="device_name">Nama di mesin</label>
                            <input
                                class="form-control"
                                id="device_name"
                                name="device_name"
                                type="text"
                                value="<?= esc($deviceNameValue, 'attr') ?>"
                                maxlength="150"
                            >
                            <div class="form-text">Kosongkan untuk memakai nama lengkap.</div>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label" for="department_id">Departemen</label>
                            <select class="form-select" id="department_id" name="department_id" required>
                                <option value="">— Pilih departemen —</option>
                                <?php foreach ($departments as $department): ?>
                                    <?php $departmentIdOption = (int) ($department['id'] ?? 0); ?>
                                    <option
                                        value="<?= esc($departmentIdOption, 'attr') ?>"
                                        <?= $departmentValue === (string) $departmentIdOption ? 'selected' : '' ?>
                                    >
                                        <?= esc((string) ($department['code'] ?? '')) ?> — <?= esc((string) ($department['name'] ?? '')) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label" for="position">Jabatan</label>
                            <input
                                class="form-control"
                                id="position"
                                name="position"
                                type="text"
                                value="<?= esc($positionValue, 'attr') ?>"
                                maxlength="100"
                            >
                        </div>

                        <div class="col-md-3">
                            <label class="form-label" for="join_date">Tanggal masuk</label>
                            <input
                                class="form-control"
                                id="join_date"
                                name="join_date"
                                type="date"
                                value="<?= esc($joinValue, 'attr') ?>"
                            >
                        </div>

                        <div class="col-md-3">
                            <label class="form-label" for="resign_date">Tanggal resign</label>
                            <input
                                class="form-control"
                                id="resign_date"
                                name="resign_date"
                                type="date"
                                value="<?= esc($resignValue, 'attr') ?>"
                            >
                        </div>
                    </div>

                    <div class="d-flex gap-2 mt-4">
                        <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Simpan perubahan' : 'Simpan' ?></button>
                        <a class="btn btn-outline-secondary" href="<?= site_url('employees') ?>">Batal</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
