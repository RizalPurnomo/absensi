<?php

/**
 * Halaman 404 yang ditampilkan ketika route tidak ditemukan.
 *
 * Memakai layout utama agar pengalaman pengguna konsisten, termasuk saat
 * pengguna sudah login dan menu sidebar tetap tersedia.
 */
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Halaman Tidak Ditemukan<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm app-narrow">
    <div class="card-body text-center p-5">
        <p class="display-4 text-warning">404</p>
        <p class="h5">Halaman tidak ditemukan</p>
        <p class="text-body-secondary">Alamat yang Anda buka tidak tersedia atau sudah dipindahkan.</p>
        <a class="btn btn-primary" href="<?= site_url('/') ?>">Kembali ke dashboard</a>
    </div>
</div>
<?= $this->endSection() ?>
