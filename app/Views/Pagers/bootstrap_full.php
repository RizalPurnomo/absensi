<?php

use CodeIgniter\Pager\PagerRenderer;

/**
 * Template paginasi Bootstrap 5 untuk daftar sisi server.
 *
 * Alias template didaftarkan sebagai `bootstrap_full` di
 * `app/Config/Pager.php` dan dipakai lewat `$pager->links($group, 'bootstrap_full')`.
 *
 * @var PagerRenderer $pager renderer halaman untuk grup paginasi aktif
 */
$pager->setSurroundCount(2);
?>
<?php if ($pager->getPageCount() > 1): ?>
    <nav aria-label="Navigasi halaman">
        <ul class="pagination pagination-sm justify-content-center mb-0">
            <li class="page-item<?= $pager->hasPreviousPage() ? '' : ' disabled' ?>">
                <a
                    class="page-link"
                    href="<?= esc($pager->getPreviousPage() ?? '#') ?>"
                    aria-label="Halaman sebelumnya"
                    <?= $pager->hasPreviousPage() ? '' : 'tabindex="-1" aria-disabled="true"' ?>
                >
                    Sebelumnya
                </a>
            </li>

            <?php foreach ($pager->links() as $link): ?>
                <li class="page-item<?= $link['active'] ? ' active' : '' ?>">
                    <a
                        class="page-link"
                        href="<?= esc($link['uri']) ?>"
                        <?= $link['active'] ? 'aria-current="page"' : '' ?>
                    >
                        <?= esc((string) $link['title']) ?>
                    </a>
                </li>
            <?php endforeach; ?>

            <li class="page-item<?= $pager->hasNextPage() ? '' : ' disabled' ?>">
                <a
                    class="page-link"
                    href="<?= esc($pager->getNextPage() ?? '#') ?>"
                    aria-label="Halaman berikutnya"
                    <?= $pager->hasNextPage() ? '' : 'tabindex="-1" aria-disabled="true"' ?>
                >
                    Berikutnya
                </a>
            </li>
        </ul>
    </nav>
<?php endif; ?>
