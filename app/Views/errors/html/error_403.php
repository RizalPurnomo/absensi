<?php

/**
 * Halaman 403 yang ditampilkan ketika role pengguna tidak memiliki akses.
 *
 * Dipakai oleh RoleFilter dan memakai layout utama agar pengalaman pengguna
 * tetap konsisten dengan halaman lain.
 */
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Akses Ditolak<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm app-narrow">
    <div class="card-body text-center p-5">
        <h2 class="display-4 text-danger">403</h2>
        <p class="h5">Akses ditolak</p>
        <p class="text-body-secondary">Anda tidak memiliki hak untuk membuka halaman ini.</p>
        <a class="btn btn-primary" href="<?= site_url('/') ?>">Kembali ke dashboard</a>
    </div>
</div>
<?= $this->endSection() ?>
