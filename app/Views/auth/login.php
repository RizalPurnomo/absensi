<?php

/**
 * Form login aplikasi absensi.
 *
 * Field `username` dipertahankan saat gagal; password tidak pernah diisi
 * ulang. Flash message ditampilkan oleh layout utama.
 */
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Masuk<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-md-6 col-lg-4">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <h2 class="h5 mb-3">Masuk ke akun Anda</h2>
                <p class="text-body-secondary">Gunakan akun yang diberikan administrator.</p>

                <form action="<?= site_url('login') ?>" method="post" novalidate>
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label class="form-label" for="username">Username</label>
                        <input class="form-control" id="username" name="username" type="text" value="<?= esc((string) old('username', '')) ?>" required autocomplete="username">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="password">Password</label>
                        <input class="form-control" id="password" name="password" type="password" required autocomplete="current-password">
                    </div>
                    <button class="btn btn-primary w-100" type="submit">Masuk</button>
                </form>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
