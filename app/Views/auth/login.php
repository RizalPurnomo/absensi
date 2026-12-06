<?php
/**
 * Form login aplikasi absensi.
 *
 * Field `username` dipertahankan saat gagal; password tidak pernah diisi ulang.
 */
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Masuk - Absensi</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-5 col-lg-4">
            <div class="card shadow-sm">
                <div class="card-body p-4">
                    <h1 class="h4 mb-3">Masuk</h1>
                    <p class="text-body-secondary">Masuk untuk mengakses aplikasi absensi.</p>

                    <?php if (session('error')): ?>
                        <div class="alert alert-danger" role="alert"><?= esc((string) session('error')) ?></div>
                    <?php endif; ?>
                    <?php if (session('success')): ?>
                        <div class="alert alert-success" role="alert"><?= esc((string) session('success')) ?></div>
                    <?php endif; ?>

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
</main>
</body>
</html>
