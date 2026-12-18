<?php

/**
 * Form tambah atau ubah akun pengguna.
 *
 * Nilai input dipertahankan saat validasi gagal melalui helper `old()`.
 * Password tidak dipertahankan dan wajib diisi saat akun baru; saat ubah
 * akun, password boleh dikosongkan untuk mempertahankan password lama.
 *
 * Aturan bisnis: docs/PRD.md §2.3 dan docs/UI_REPORTS.md §7.1–§7.2.
 *
 * @var array<string, mixed>|null  $user        baris akun, atau null untuk tambah
 * @var bool                       $isEdit      true bila mengubah akun
 * @var list<array<string, mixed>> $departments departemen yang dapat dipilih
 * @var list<array{value:string,label:string}> $roles daftar peran yang tersedia
 */
$user        = $user ?? null;
$isEdit      = (bool) ($isEdit ?? false);
$departments = $departments ?? [];
$roles       = $roles ?? [];

$userId = $user === null ? 0 : (int) ($user['id'] ?? 0);
$action = $isEdit ? site_url('users/' . $userId) : site_url('users');

$usernameValue = (string) old('username', $user['username'] ?? '');
$nameValue     = (string) old('name', $user['name'] ?? '');
$roleValue     = (string) old('role', $user['role'] ?? 'hr');
$departmentValue = (string) old('department_id', $user['department_id'] ?? '');
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?><?= $isEdit ? 'Ubah Pengguna' : 'Tambah Pengguna' ?><?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('users') ?>">Kembali ke daftar</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <form action="<?= esc($action, 'attr') ?>" method="post" novalidate>
                    <?= csrf_field() ?>

                    <div class="mb-3">
                        <label class="form-label" for="username">Username</label>
                        <input
                            class="form-control font-monospace"
                            id="username"
                            name="username"
                            type="text"
                            value="<?= esc($usernameValue, 'attr') ?>"
                            maxlength="100"
                            required
                            autocomplete="off"
                        >
                        <div class="form-text">Gunakan huruf, angka, titik, garis bawah, atau tanda hubung.</div>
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

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="role">Peran</label>
                            <select class="form-select" id="role" name="role" required>
                                <?php foreach ($roles as $role): ?>
                                    <?php $value = (string) ($role['value'] ?? ''); ?>
                                    <option value="<?= esc($value, 'attr') ?>"<?= $roleValue === $value ? ' selected' : '' ?>>
                                        <?= esc((string) ($role['label'] ?? $value)) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="department_id">Departemen</label>
                            <select class="form-select" id="department_id" name="department_id">
                                <option value="">— Tanpa departemen —</option>
                                <?php foreach ($departments as $department): ?>
                                    <?php $departmentId = (int) ($department['id'] ?? 0); ?>
                                    <option value="<?= esc($departmentId, 'attr') ?>"<?= $departmentValue === (string) $departmentId ? ' selected' : '' ?>>
                                        <?= esc((string) ($department['code'] ?? '')) ?> — <?= esc((string) ($department['name'] ?? '')) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">Wajib diisi untuk peran supervisor.</div>
                        </div>
                    </div>

                    <hr class="my-4">

                    <div class="mb-3">
                        <label class="form-label" for="password"><?= $isEdit ? 'Password baru (opsional)' : 'Password awal' ?></label>
                        <input
                            class="form-control"
                            id="password"
                            name="password"
                            type="password"
                            autocomplete="new-password"
                            <?= $isEdit ? '' : 'required ' ?>minlength="8"
                        >
                        <div class="form-text">
                            <?= $isEdit
                                ? 'Kosongkan bila tidak ingin mengganti password. Jika diisi, akun wajib mengganti password saat login.'
                                : 'Minimal 8 karakter. Akun baru wajib mengganti password saat login pertama.' ?>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label" for="confirm_password">Konfirmasi password</label>
                        <input
                            class="form-control"
                            id="confirm_password"
                            name="confirm_password"
                            type="password"
                            autocomplete="new-password"
                            <?= $isEdit ? '' : 'required ' ?>minlength="8"
                        >
                    </div>

                    <div class="d-flex gap-2">
                        <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Simpan perubahan' : 'Simpan' ?></button>
                        <a class="btn btn-outline-secondary" href="<?= site_url('users') ?>">Batal</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
