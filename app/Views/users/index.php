<?php

/**
 * Halaman daftar akun pengguna.
 *
 * Menampilkan pencarian, tabel akun beserta peran dan status, serta aksi ubah,
 * nonaktifkan, dan aktifkan. Nilai database di-escape oleh komponen tabel;
 * HTML tombol dibuat di sini karena tepercaya.
 *
 * Aturan bisnis: docs/PRD.md §2.3 dan docs/UI_REPORTS.md §7.1–§7.2.
 *
 * @var list<array<string, mixed>> $items  baris akun dari service
 * @var int                        $total  jumlah akun yang cocok filter
 * @var string                     $search kata kunci aktif
 * @var \CodeIgniter\Pager\Pager   $pager  pager yang sudah diisi controller
 */
$items  = $items ?? [];
$total  = $total ?? 0;
$search = $search ?? '';

$rows = array_map(
    static function (array $user): array {
        $id       = (int) ($user['id'] ?? 0);
        $username = (string) ($user['username'] ?? '');
        $isActive = (bool) ($user['is_active'] ?? false);
        $action   = $isActive ? 'deactivate' : 'activate';
        $label    = $isActive ? 'Nonaktifkan' : 'Aktifkan';
        $class    = $isActive ? 'btn-outline-danger' : 'btn-outline-success';

        $actions = '<div class="d-flex flex-wrap gap-1">'
            . '<a class="btn btn-sm btn-outline-primary" href="'
            . esc(site_url('users/' . $id . '/edit'), 'attr') . '">Ubah</a>'
            . '<form action="' . esc(site_url('users/' . $id . '/' . $action), 'attr') . '" method="post" '
            . 'onsubmit="return confirm(\'' . esc($label . ' akun ' . $username . '?', 'attr') . '\')">'
            . csrf_field()
            . '<button class="btn btn-sm ' . $class . '" type="submit">' . $label . '</button>'
            . '</form></div>';

        $lastLogin = (string) ($user['last_login_at'] ?? '');

        return [
            ['text' => $username, 'class' => 'font-monospace fw-semibold'],
            (string) ($user['name'] ?? ''),
            (string) ($user['role'] ?? ''),
            (string) ($user['department_name'] ?? '-'),
            [
                'text'  => $isActive ? 'Aktif' : 'Nonaktif',
                'class' => $isActive ? 'text-success' : 'text-body-secondary',
            ],
            $lastLogin === '' ? '-' : $lastLogin,
            ['html' => $actions],
        ];
    },
    $items,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Pengguna<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-primary btn-sm" href="<?= site_url('users/new') ?>">Tambah pengguna</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('users') ?>" method="get">
            <div class="col-sm-6 col-lg-4">
                <label class="form-label" for="filter-q">Cari username atau nama</label>
                <input
                    class="form-control"
                    id="filter-q"
                    name="q"
                    type="search"
                    value="<?= esc($search, 'attr') ?>"
                    maxlength="100"
                >
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('users') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Daftar pengguna</span>
        <span class="text-body-secondary small"><?= esc($total) ?> pengguna ditemukan</span>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['Username', 'Nama', 'Peran', 'Departemen', 'Status', 'Login terakhir', 'Aksi'],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada pengguna yang cocok dengan filter.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
