<?php
/**
 * Halaman 403 yang ditampilkan ketika role pengguna tidak memiliki akses.
 *
 * Dipakai oleh RoleFilter sebagai pengganti halaman error bawaan framework.
 */
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Akses Ditolak - Absensi</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-5">
    <div class="card shadow-sm mx-auto" style="max-width: 36rem;">
        <div class="card-body text-center p-5">
            <h1 class="display-4 text-danger">403</h1>
            <h2 class="h5">Akses ditolak</h2>
            <p class="text-body-secondary">Anda tidak memiliki hak untuk membuka halaman ini.</p>
            <a class="btn btn-primary" href="<?= site_url('/') ?>">Kembali ke dashboard</a>
        </div>
    </div>
</main>
</body>
</html>
