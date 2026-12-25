<?php

/**
 * Halaman daftar shift kerja.
 *
 * Menampilkan pencarian, filter status, tabel shift beserta warna, hari
 * default, jam, lintas hari, istirahat, dan toleransi, serta aksi
 * ubah/aktifkan/hapus. Seluruh nilai dari database di-escape oleh komponen
 * tabel; HTML tombol aksi dibuat di sini karena tepercaya.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-4, docs/UI_REPORTS.md bagian 7.1, dan T-038.
 *
 * @var list<array<string, mixed>> $items  baris shift dari service
 * @var int                        $total  jumlah shift yang cocok filter
 * @var string                     $search kata kunci aktif
 * @var string                     $status filter status aktif
 * @var \CodeIgniter\Pager\Pager   $pager  pager yang sudah diisi controller
 */
$items  = $items ?? [];
$total  = $total ?? 0;
$search = $search ?? '';
$status = $status ?? '';

$statusLabels = ['active' => 'Aktif', 'inactive' => 'Nonaktif'];
$statusClass  = ['active' => 'success', 'inactive' => 'secondary'];
$dayLabels    = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];

$rows = array_map(
    static function (array $shift) use ($statusLabels, $statusClass, $dayLabels): array {
        $id         = (int) ($shift['id'] ?? 0);
        $code       = (string) ($shift['code'] ?? '');
        $isActive   = (int) ($shift['is_active'] ?? 0) === 1;
        $isOvernight = (int) ($shift['is_overnight'] ?? 0) === 1;
        $statusKey  = $isActive ? 'active' : 'inactive';

        $color     = (string) ($shift['color'] ?? '#0d6efd');
        $colorHtml = '<span class="d-inline-block rounded border align-middle" style="width:1.25rem;height:1.25rem;background-color:'
            . esc($color, 'attr') . '"></span> <span class="font-monospace small">'
            . esc($color) . '</span>';

        $dayDigits   = (string) ($shift['default_days'] ?? '');
        $dayNames    = array_map(
            static fn (string $digit): string => $dayLabels[(int) $digit] ?? '',
            $dayDigits === '' ? [] : str_split($dayDigits),
        );
        $defaultDays = $dayNames === [] ? '-' : implode(', ', $dayNames);

        $timeHtml = '<span class="font-monospace">'
            . esc(format_time(is_string($shift['start_time'] ?? null) ? $shift['start_time'] : null))
            . '&ndash;'
            . esc(format_time(is_string($shift['end_time'] ?? null) ? $shift['end_time'] : null))
            . '</span>';

        if ($isOvernight) {
            $timeHtml .= ' <span class="badge text-bg-info">+1 hari</span>';
        }

        $breakStart = is_string($shift['break_start'] ?? null) ? $shift['break_start'] : null;
        $breakText  = $breakStart === null
            ? '-'
            : format_time($breakStart) . ' / ' . (int) ($shift['break_duration_min'] ?? 0) . ' mnt';

        $toleranceText = 'Telat ' . (int) ($shift['late_tolerance_min'] ?? 0)
            . ' mnt · Pulang cepat ' . (int) ($shift['early_leave_tolerance_min'] ?? 0) . ' mnt';

        $statusHtml = '<span class="badge text-bg-' . $statusClass[$statusKey] . '">'
            . esc($statusLabels[$statusKey]) . '</span>';

        $statusForm = $isActive
            ? '<form action="' . esc(site_url('shifts/' . $id . '/deactivate'), 'attr') . '" method="post" '
                . 'onsubmit="return confirm(\'Nonaktifkan shift ' . esc($code, 'attr') . '?\')">'
                . csrf_field()
                . '<button class="btn btn-sm btn-outline-warning" type="submit">Nonaktifkan</button>'
                . '</form>'
            : '<form action="' . esc(site_url('shifts/' . $id . '/activate'), 'attr') . '" method="post" '
                . 'onsubmit="return confirm(\'Aktifkan kembali shift ' . esc($code, 'attr') . '?\')">'
                . csrf_field()
                . '<button class="btn btn-sm btn-outline-success" type="submit">Aktifkan</button>'
                . '</form>';

        $deleteForm = '<form action="' . esc(site_url('shifts/' . $id . '/delete'), 'attr') . '" method="post" '
            . 'onsubmit="return confirm(\'Hapus shift ' . esc($code, 'attr') . '? Shift yang sudah dipakai tidak dapat dihapus.\')">'
            . csrf_field()
            . '<button class="btn btn-sm btn-outline-danger" type="submit">Hapus</button>'
            . '</form>';

        $actions = '<div class="d-flex flex-wrap gap-1">'
            . '<a class="btn btn-sm btn-outline-primary" href="'
            . esc(site_url('shifts/' . $id . '/edit'), 'attr') . '">Ubah</a>'
            . $statusForm
            . $deleteForm
            . '</div>';

        return [
            ['text' => $code, 'class' => 'font-monospace fw-semibold'],
            (string) ($shift['name'] ?? ''),
            ['html' => $colorHtml],
            $defaultDays,
            ['html' => $timeHtml],
            $breakText,
            ['text' => $toleranceText, 'class' => 'small text-body-secondary'],
            ['html' => $statusHtml],
            ['html' => $actions],
        ];
    },
    $items,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Shift Kerja<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-primary btn-sm" href="<?= site_url('shifts/new') ?>">Tambah shift</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('shifts') ?>" method="get">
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
                <a class="btn btn-outline-secondary" href="<?= site_url('shifts') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Daftar shift</span>
        <span class="text-body-secondary small"><?= esc($total) ?> shift ditemukan</span>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['Kode', 'Nama', 'Warna', 'Hari default', 'Jam', 'Istirahat', 'Toleransi', 'Status', 'Aksi'],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada shift yang cocok dengan filter.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
