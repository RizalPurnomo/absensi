<?php

/**
 * Halaman daftar departemen.
 *
 * Menampilkan pencarian, tabel departemen beserta induk dan kepala, serta aksi
 * ubah/hapus. Seluruh nilai dari database di-escape oleh komponen tabel; HTML
 * tombol aksi dibuat di sini karena tepercaya.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-1 dan docs/UI_REPORTS.md A7.1.
 *
 * @var list<array<string, mixed>> $items  baris departemen dari service
 * @var int                        $total  jumlah departemen yang cocok filter
 * @var string                     $search kata kunci aktif
 * @var \CodeIgniter\Pager\Pager   $pager  pager yang sudah diisi controller
 */
$items  = $items ?? [];
$total  = $total ?? 0;
$search = $search ?? '';

$rows = array_map(
    static function (array $department): array {
        $id   = (int) ($department['id'] ?? 0);
        $code = (string) ($department['code'] ?? '');

        $actions = '<div class="d-flex flex-wrap gap-1">'
            . '<a class="btn btn-sm btn-outline-primary" href="'
            . esc(site_url('departments/' . $id . '/edit'), 'attr') . '">Ubah</a>'
            . '<form action="' . esc(site_url('departments/' . $id . '/delete'), 'attr') . '" method="post" '
            . 'onsubmit="return confirm(\'Hapus departemen ' . esc($code, 'attr') . '?\')">'
            . csrf_field()
            . '<button class="btn btn-sm btn-outline-danger" type="submit">Hapus</button>'
            . '</form></div>';

        return [
            ['text' => $code, 'class' => 'font-monospace fw-semibold'],
            (string) ($department['name'] ?? ''),
            (string) ($department['parent_name'] ?? '-'),
            (string) ($department['head_name'] ?? '-'),
            ['html' => $actions],
        ];
    },
    $items,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Departemen<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-primary btn-sm" href="<?= site_url('departments/new') ?>">Tambah departemen</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('departments') ?>" method="get">
            <div class="col-sm-6 col-lg-4">
                <label class="form-label" for="filter-q">Cari kode atau nama</label>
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
                <a class="btn btn-outline-secondary" href="<?= site_url('departments') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Daftar departemen</span>
        <span class="text-body-secondary small"><?= esc($total) ?> departemen ditemukan</span>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['Kode', 'Nama', 'Induk', 'Kepala', 'Aksi'],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada departemen yang cocok dengan filter.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
