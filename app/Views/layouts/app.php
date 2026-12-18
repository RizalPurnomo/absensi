<?php

use Config\Services;

/**
 * Layout utama seluruh halaman aplikasi absensi.
 *
 * Halaman anak memakai `$this->extend('layouts/app')` lalu mengisi section
 * `title`, `page_actions` (opsional), dan `content`. Halaman tamu memakai
 * layout yang sama tanpa sidebar; pengguna yang wajib mengganti password juga
 * belum melihat menu sampai password berhasil diubah.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.1 dan §7.2.
 */

$auth              = Services::auth();
$user              = $auth->currentUser();
$isAuthenticated   = is_array($user);
$mustChangePassword = $isAuthenticated && $auth->mustChangePassword();
$role              = $isAuthenticated ? (string) ($user['role'] ?? '') : '';
$menu              = $isAuthenticated && ! $mustChangePassword
    ? Services::navigation()->itemsFor($role)
    : [];
$pageTitle         = trim($this->renderSection('title'));
$pageTitle         = $pageTitle === '' ? 'Absensi' : $pageTitle;
$hasMenu           = $menu !== [];
$mainClass         = $hasMenu ? 'col-md-9 col-lg-10' : 'col-12';
$contentClass      = $isAuthenticated && ! $hasMenu ? 'app-narrow' : '';
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Aplikasi absensi PKC Matraman">
    <title><?= esc($pageTitle) ?> - Absensi PKC Matraman</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= base_url('assets/css/app.css') ?>" rel="stylesheet">
</head>
<body class="bg-body-tertiary">
<a class="visually-hidden-focusable position-absolute top-0 start-0 m-2 p-2 bg-white rounded" href="#main-content">
    Lewati ke konten
</a>

<?php if ($isAuthenticated): ?>
    <?= $this->include('layouts/partials/topbar') ?>

    <div class="container-fluid">
        <div class="row g-0">
            <?php if ($hasMenu): ?>
                <aside class="col-md-3 col-lg-2 app-sidebar border-end bg-white">
                    <div class="collapse d-md-block" id="appSidebar">
                        <?= $this->include('layouts/partials/sidebar') ?>
                    </div>
                </aside>
            <?php endif; ?>

            <main id="main-content" class="<?= esc($mainClass, 'attr') ?> px-3 px-lg-4 py-4">
                <div class="<?= esc($contentClass, 'attr') ?>">
                    <?= $this->include('layouts/partials/flash') ?>

                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <h1 class="h4 mb-0"><?= esc($pageTitle) ?></h1>
                        <?= $this->renderSection('page_actions') ?>
                    </div>

                    <?= $this->renderSection('content') ?>
                </div>
            </main>
        </div>
    </div>
<?php else: ?>
    <main id="main-content" class="container py-5">
        <?= $this->include('layouts/partials/flash') ?>
        <?= $this->renderSection('content') ?>
    </main>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" defer></script>
<?= $this->renderSection('scripts') ?>
</body>
</html>
