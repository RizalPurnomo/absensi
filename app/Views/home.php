<?php
/**
 * Halaman awal sementara yang menampilkan identitas pengguna yang login.
 *
 * Template lengkap dan menu sesuai role akan dibangun pada T-004.
 */
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard - Absensi</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-5">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0">Absensi PKC Matraman</h1>
        <form action="<?= site_url('logout') ?>" method="post">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-outline-secondary">Keluar</button>
        </form>
    </div>

    <div class="card shadow-sm">
        <div class="card-body">
            <h2 class="h5">Selamat datang, <?= esc($user['name'] ?? '') ?></h2>
            <p class="text-body-secondary mb-0">
                Login sebagai <strong><?= esc($user['role'] ?? '') ?></strong>.
                Menu dan laporan akan tersedia pada task berikutnya.
            </p>
        </div>
    </div>
</main>
</body>
</html>
