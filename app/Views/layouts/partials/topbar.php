<?php

use App\Domain\Auth\Role;
use Config\Services;

/**
 * Bar navigasi atas untuk pengguna yang sudah login.
 *
 * Menampilkan identitas pengguna, tombol menu responsive, dan form logout
 * yang selalu menyertakan token CSRF.
 */
$auth       = Services::auth();
$user       = $auth->currentUser();
$userName   = is_array($user) ? (string) ($user['name'] ?? $user['username'] ?? '') : '';
$role       = is_array($user) ? (string) ($user['role'] ?? '') : '';
$roleLabel  = Role::tryFrom($role)?->label() ?? ucfirst($role);
$showMenuToggle = is_array($user)
    && ! $auth->mustChangePassword()
    && Services::navigation()->itemsFor($role) !== [];
?>
<nav class="navbar navbar-expand navbar-dark bg-dark shadow-sm sticky-top" aria-label="Navigasi utama">
    <div class="container-fluid gap-2">
        <?php if ($showMenuToggle): ?>
            <button
                class="navbar-toggler d-md-none"
                type="button"
                data-bs-toggle="collapse"
                data-bs-target="#appSidebar"
                aria-controls="appSidebar"
                aria-expanded="false"
                aria-label="Buka atau tutup menu"
            >
                <span class="navbar-toggler-icon"></span>
            </button>
        <?php endif; ?>

        <a class="navbar-brand me-auto text-truncate" href="<?= site_url('/') ?>">Absensi PKC Matraman</a>

        <div class="d-flex align-items-center gap-2 gap-sm-3 text-white">
            <div class="text-end lh-sm d-none d-sm-block">
                <div class="small fw-semibold"><?= esc($userName) ?></div>
                <div class="small text-white-50"><?= esc($roleLabel) ?></div>
            </div>
            <form action="<?= site_url('logout') ?>" method="post" class="mb-0">
                <?= csrf_field() ?>
                <button class="btn btn-sm btn-outline-light" type="submit">Keluar</button>
            </form>
        </div>
    </div>
</nav>
