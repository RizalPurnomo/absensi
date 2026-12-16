<?php

/**
 * Halaman daftar mesin absensi.
 *
 * Menampilkan filter pencarian/status, tabel ringkas device beserta status
 * online, dan paginasi sisi server. Seluruh data dari database di-escape oleh
 * komponen tabel; HTML tombol aksi dibuat di sini karena tepercaya.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.1 dan §7.3.
 *
 * @var list<array<string, mixed>> $items  baris device yang sudah didekorasi service
 * @var int                        $total  jumlah device yang cocok filter
 * @var string                     $search kata kunci aktif
 * @var string                     $status status device aktif, atau string kosong
 * @var \CodeIgniter\Pager\Pager   $pager  pager yang sudah diisi controller
 */
$items  = $items ?? [];
$total  = $total ?? 0;
$search = $search ?? '';
$status = $status ?? '';

$statusOptions = [
    ''         => 'Semua status',
    'pending'  => 'Menunggu',
    'active'   => 'Aktif',
    'disabled' => 'Nonaktif',
];

$badgeClass = static fn (string $value): string => match ($value) {
    'active'   => 'success',
    'pending'  => 'warning',
    'disabled' => 'secondary',
    default    => 'secondary',
};

$rows = array_map(
    static function (array $device) use ($badgeClass): array {
        $statusValue = (string) ($device['status'] ?? '');
        $isOnline    = (bool) ($device['is_online'] ?? false);

        return [
            (string) ($device['serial_number'] ?? ''),
            (string) ($device['name'] ?? ''),
            (string) ($device['location'] ?? '-'),
            ['html' => '<span class="badge text-bg-' . $badgeClass($statusValue) . '">'
                . esc((string) ($device['status_label'] ?? '-')) . '</span>'],
            ['html' => $isOnline
                ? '<span class="badge text-bg-success">Online</span>'
                : '<span class="badge text-bg-secondary">Offline</span>'],
            format_date(is_string($device['last_seen_at'] ?? null) ? $device['last_seen_at'] : null, 'd-m-Y H:i'),
            ['html' => '<a class="btn btn-sm btn-outline-primary" href="'
                . esc(site_url('devices/' . (int) ($device['id'] ?? 0)), 'attr') . '">Detail</a>'],
        ];
    },
    $items,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Device<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-primary btn-sm" href="<?= site_url('devices/users') ?>">Pegawai mesin</a>
<a class="btn btn-outline-primary btn-sm" href="<?= site_url('devices/unmapped-pins') ?>">PIN belum terdaftar</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('devices') ?>" method="get">
            <div class="col-sm-6 col-lg-4">
                <label class="form-label" for="filter-q">Cari serial, nama, atau lokasi</label>
                <input
                    class="form-control"
                    id="filter-q"
                    name="q"
                    type="search"
                    value="<?= esc($search, 'attr') ?>"
                    maxlength="100"
                >
            </div>
            <div class="col-sm-4 col-lg-3">
                <label class="form-label" for="filter-status">Status</label>
                <select class="form-select" id="filter-status" name="status">
                    <?php foreach ($statusOptions as $value => $label): ?>
                        <option value="<?= esc($value, 'attr') ?>"<?= $status === $value ? ' selected' : '' ?>>
                            <?= esc($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('devices') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Daftar mesin</span>
        <span class="text-body-secondary small"><?= esc($total) ?> device ditemukan</span>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['Serial', 'Nama', 'Lokasi', 'Status', 'Online', 'Terakhir terlihat', 'Aksi'],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada device yang cocok dengan filter.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
