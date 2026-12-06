<?php

/**
 * Form ganti password untuk pengguna yang sedang login.
 *
 * Ditampilkan normal dari menu/proses login, dan juga saat admin awal
 * diwajibkan mengganti password. Layout menyembunyikan menu selama status
 * wajib ganti password masih aktif.
 */
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Ganti Password<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <?php if (! empty($mustChangePassword)): ?>
                    <div class="alert alert-warning" role="alert">
                        Ini adalah login pertama atau password Anda masih wajib diganti.
                    </div>
                <?php endif; ?>

                <p class="text-body-secondary">Masukkan password lama, lalu tentukan password baru minimal 8 karakter.</p>

                <form action="<?= site_url('change-password') ?>" method="post" novalidate>
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label class="form-label" for="current_password">Password lama</label>
                        <input class="form-control" id="current_password" name="current_password" type="password" required autocomplete="current-password">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="new_password">Password baru</label>
                        <input class="form-control" id="new_password" name="new_password" type="password" required minlength="8" autocomplete="new-password">
                        <div class="form-text">Minimal 8 karakter.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="confirm_password">Konfirmasi password baru</label>
                        <input class="form-control" id="confirm_password" name="confirm_password" type="password" required autocomplete="new-password">
                    </div>
                    <button class="btn btn-primary w-100" type="submit">Simpan password</button>
                </form>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
