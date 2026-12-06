<?php

use Config\Services;

/**
 * Sidebar menu yang sudah difilter sesuai role pengguna.
 *
 * Menu dihitung ulang dari service agar partial tetap mandiri saat dipanggil
 * dengan `$this->include()` (data include tidak otomatis diwarisi).
 */
$auth        = Services::auth();
$user        = $auth->currentUser();
$role        = is_array($user) ? (string) ($user['role'] ?? '') : '';
$navigation  = Services::navigation();
$menu        = is_array($user) && ! $auth->mustChangePassword()
    ? $navigation->itemsFor($role)
    : [];
$currentPath = trim(uri_string(), '/');
?>
<div class="app-sidebar-inner p-3">
    <p class="text-uppercase text-body-secondary small fw-semibold mb-2">Menu</p>
    <ul class="nav nav-pills flex-column gap-1">
        <?php foreach ($menu as $item): ?>
            <?php $isActive = $navigation->isActive($item->route, $currentPath); ?>
            <li class="nav-item">
                <a
                    class="nav-link<?= $isActive ? ' active' : '' ?>"
                    href="<?= site_url($item->route) ?>"
                    <?= $isActive ? 'aria-current="page"' : '' ?>
                >
                    <?= esc($item->label) ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
