<?php
/**
 * Form ganti password untuk pengguna yang sedang login.
 *
 * Ditampilkan normal dari menu/proses login, dan juga saat admin awal
 * diwajibkan mengganti password.
 */
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ganti Password - Absensi</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-6 col-lg-5">
            <div class="card shadow-sm">
                <div class="card-body p-4">
                    <h1 class="h4 mb-3">Ganti Password</h1>

                    <?php if (! empty($mustChangePassword)): ?>
                        <div class="alert alert-warning" role="alert">
                            Ini adalah login pertama atau password Anda masih wajib diganti.
                        </div>
                    <?php endif; ?>

                    <?php if (session('error')): ?>
                        <div class="alert alert-danger" role="alert"><?= esc((string) session('error')) ?></div>
                    <?php endif; ?>
                    <?php if (session('success')): ?>
                        <div class="alert alert-success" role="alert"><?= esc((string) session('success')) ?></div>
                    <?php endif; ?>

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

                    <form action="<?= site_url('logout') ?>" method="post" class="mt-3">
                        <?= csrf_field() ?>
                        <button class="btn btn-link w-100 text-secondary" type="submit">Keluar</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>
</body>
</html>
