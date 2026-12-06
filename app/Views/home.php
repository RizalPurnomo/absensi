<?php

/**
 * Halaman dashboard setelah pengguna berhasil login.
 *
 * Kartu ringkasan kehadiran akan diisi pada T-029. Untuk saat ini halaman
 * menampilkan sambutan dan memastikan layout serta menu sesuai role bekerja.
 *
 * @var array<string, mixed>|null $user pengguna yang sedang login
 */
$user        = $user ?? [];
$displayName = (string) ($user['name'] ?? $user['username'] ?? '');
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Dashboard<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm">
    <div class="card-body p-4">
        <h2 class="h5">Selamat datang, <?= esc($displayName) ?></h2>
        <p class="text-body-secondary mb-0">
            Pilih menu di samping untuk mulai bekerja. Ringkasan kehadiran akan tersedia pada tahap berikutnya.
        </p>
    </div>
</div>
<?= $this->endSection() ?>
