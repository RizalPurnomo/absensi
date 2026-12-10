<?php

/**
 * Halaman daftar master jenis exception.
 *
 * Menampilkan pencarian kode/nama, filter status, tabel pengaruh jenis
 * terhadap kehadiran/payroll, serta aksi ubah, aktif/nonaktif, dan hapus.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5 dan docs/DATABASE.md.
 *
 * @var list<array<string, mixed>> $items  baris jenis exception dari service
 * @var int                        $total  jumlah jenis exception yang cocok filter
 * @var string                     $search kata kunci aktif
 * @var string                     $status filter status aktif
 * @var \CodeIgniter\Pager\Pager   $pager  pager yang sudah diisi controller
 */
$items  = $items ?? [];
$total  = $total ?? 0;
$search = $search ?? '';
$status = $status ?? '';

$yesNo = static fn (int $value): array => $value === 1
    ? ['html' => '<span class="badge text-bg-success">Ya</span>']
    : ['html' => '<span class="badge text-bg-secondary">Tidak</span>'];

$rows = array_map(
    static function (array $type) use ($yesNo): array {
        $id          = (int) ($type['id'] ?? 0);
        $code        = (string) ($type['code'] ?? '');
        $isActive    = (int) ($type['is_active'] ?? 0) === 1;

        $statusHtml = $isActive
            ? '<span class="badge text-bg-success">Aktif</span>'
            : '<span class="badge text-bg-secondary">Nonaktif</span>';

        $statusForm = $isActive
            ? '<form action="' . esc(site_url('exceptions/types/' . $id . '/deactivate'), 'attr') . '" method="post" '
                . 'onsubmit="return confirm(\'Nonaktifkan jenis ' . esc($code, 'attr') . '?\')">'
                . csrf_field()
                . '<button class="btn btn-sm btn-outline-warning" type="submit">Nonaktifkan</button>'
                . '</form>'
            : '<form action="' . esc(site_url('exceptions/types/' . $id . '/activate'), 'attr') . '" method="post" '
                . 'onsubmit="return confirm(\'Aktifkan kembali jenis ' . esc($code, 'attr') . '?\')">'
                . csrf_field()
                . '<button class="btn btn-sm btn-outline-success" type="submit">Aktifkan</button>'
                . '</form>';

        $deleteForm = '<form action="' . esc(site_url('exceptions/types/' . $id . '/delete'), 'attr') . '" method="post" '
            . 'onsubmit="return confirm(\'Hapus jenis ' . esc($code, 'attr') . '? Jenis yang sudah dipakai tidak dapat dihapus.\')">'
            . csrf_field()
            . '<button class="btn btn-sm btn-outline-danger" type="submit">Hapus</button>'
            . '</form>';

        $actions = '<div class="d-flex flex-wrap gap-1">'
            . '<a class="btn btn-sm btn-outline-primary" href="'
            . esc(site_url('exceptions/types/' . $id . '/edit'), 'attr') . '">Ubah</a>'
            . $statusForm
            . $deleteForm
            . '</div>';

        return [
            ['text' => $code, 'class' => 'font-monospace fw-semibold'],
            (string) ($type['name'] ?? ''),
            $yesNo((int) ($type['counts_as_present'] ?? 0)),
            $yesNo((int) ($type['is_paid'] ?? 0)),
            $yesNo((int) ($type['requires_attachment'] ?? 0)),
            ['html' => $statusHtml],
            ['html' => $actions],
        ];
    },
    $items,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Jenis Exception<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('exceptions') ?>">Kembali ke pengajuan</a>
<a class="btn btn-primary btn-sm" href="<?= site_url('exceptions/types/new') ?>">Tambah jenis</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('exceptions/types') ?>" method="get">
            <div class="col-sm-7 col-lg-4">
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
            <div class="col-sm-5 col-lg-3">
                <label class="form-label" for="filter-status">Status</label>
                <select class="form-select" id="filter-status" name="status">
                    <option value="">Semua status</option>
                    <option value="active"<?= $status === 'active' ? ' selected' : '' ?>>Aktif</option>
                    <option value="inactive"<?= $status === 'inactive' ? ' selected' : '' ?>>Nonaktif</option>
                </select>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('exceptions/types') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Daftar jenis exception</span>
        <span class="text-body-secondary small"><?= esc($total) ?> jenis ditemukan</span>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['Kode', 'Nama', 'Dihitung Hadir', 'Dibayar', 'Lampiran Wajib', 'Status', 'Aksi'],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada jenis exception yang cocok dengan filter.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
