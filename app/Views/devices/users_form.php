<?php

/**
 * Form pembuatan pegawai dari satu baris pengguna mesin.
 *
 * PIN dan mesin ditampilkan sebagai informasi read-only; PIN yang disimpan
 * selalu diambil dari baris `device_users` oleh service, bukan dari form.
 * Isian lain dipertahankan saat validasi gagal melalui helper `old()`.
 *
 * Aturan bisnis: docs/TASKS.md T-033 dan docs/PRD.md FR-MD-2.
 *
 * @var array<string, mixed>       $user        baris pengguna mesin beserta mesinnya
 * @var list<array<string, mixed>> $departments pilihan departemen
 */
$user        = $user ?? [];
$departments = $departments ?? [];

$userId      = (int) ($user['id'] ?? 0);
$pin         = (string) ($user['pin'] ?? '');
$deviceLabel = trim((string) ($user['device_name'] ?? ''));
$serial      = (string) ($user['serial_number'] ?? '');

if ($serial !== '') {
    $deviceLabel = $deviceLabel === '' ? $serial : $deviceLabel . ' (' . $serial . ')';
}

$employeeNoValue = (string) old('employee_no', '');
$nameValue       = (string) old('name', $user['name'] ?? '');
$departmentValue = (string) old('department_id', '');
$positionValue   = (string) old('position', '');
$joinValue       = (string) old('join_date', '');
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Buat Pegawai dari Mesin<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('devices/users') ?>">Kembali ke Pegawai Mesin</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-xl-9">
        <div class="card shadow-sm mb-3">
            <div class="card-body">
                <h2 class="h6 mb-2">Data dari mesin</h2>
                <dl class="row mb-0 small">
                    <dt class="col-sm-3">Mesin</dt>
                    <dd class="col-sm-9"><?= esc($deviceLabel === '' ? '-' : $deviceLabel) ?></dd>

                    <dt class="col-sm-3">PIN</dt>
                    <dd class="col-sm-9 font-monospace fw-semibold"><?= esc($pin) ?></dd>

                    <dt class="col-sm-3">Nama di mesin</dt>
                    <dd class="col-sm-9 mb-0"><?= esc((string) ($user['name'] ?? '-')) ?></dd>
                </dl>
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-body p-4">
                <p class="text-body-secondary small">
                    PIN diambil dari baris mesin dan tidak dapat diubah di form ini. Lengkapi nomor pegawai
                    dan departemen; nama dapat disunting menjadi nama lengkap.
                </p>

                <form action="<?= site_url('devices/users/' . $userId . '/create-employee') ?>" method="post" novalidate>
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
                                type="text"
                                value="<?= esc($pin, 'attr') ?>"
                                readonly
                            >
                            <div class="form-text">Mengikuti data mesin.</div>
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
                                        <?= esc((string) ($department['code'] ?? '')) ?> —
                                        <?= esc((string) ($department['name'] ?? '')) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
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

                        <div class="col-md-6">
                            <label class="form-label" for="join_date">Tanggal masuk</label>
                            <input
                                class="form-control"
                                id="join_date"
                                name="join_date"
                                type="date"
                                value="<?= esc($joinValue, 'attr') ?>"
                            >
                        </div>
                    </div>

                    <div class="d-flex gap-2 mt-4">
                        <button class="btn btn-primary" type="submit">Simpan dan hubungkan</button>
                        <a class="btn btn-outline-secondary" href="<?= site_url('devices/users') ?>">Batal</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
