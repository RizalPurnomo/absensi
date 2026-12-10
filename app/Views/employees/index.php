<?php

/**
 * Halaman daftar pegawai.
 *
 * Menampilkan pencarian, filter status/departemen, tabel pegawai, serta aksi
 * ubah dan nonaktifkan/aktifkan. Pegawai tidak pernah dihapus fisik. Seluruh
 * nilai dari database di-escape oleh komponen tabel; HTML tombol aksi dibuat
 * di sini karena tepercaya.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-2 dan docs/UI_REPORTS.md A7.2.
 *
 * @var list<array<string, mixed>> $items        baris pegawai dari service
 * @var int                        $total        jumlah pegawai yang cocok filter
 * @var string                     $search       kata kunci aktif
 * @var string                     $status       filter status aktif
 * @var int                        $departmentId filter departemen aktif
 * @var list<array<string, mixed>> $departments  pilihan departemen
 * @var \CodeIgniter\Pager\Pager   $pager        pager yang sudah diisi controller
 */
$items        = $items ?? [];
$total        = $total ?? 0;
$search       = $search ?? '';
$status       = $status ?? '';
$departmentId = (int) ($departmentId ?? 0);
$departments  = $departments ?? [];

$statusLabels = ['active' => 'Aktif', 'inactive' => 'Nonaktif'];
$statusClass  = ['active' => 'success', 'inactive' => 'secondary'];

$rows = array_map(
    static function (array $employee) use ($statusLabels, $statusClass): array {
        $id         = (int) ($employee['id'] ?? 0);
        $employeeNo = (string) ($employee['employee_no'] ?? '');
        $isActive   = (string) ($employee['status'] ?? '') === 'active';
        $statusKey  = $isActive ? 'active' : 'inactive';

        $statusHtml = '<span class="badge text-bg-' . $statusClass[$statusKey] . '">'
            . esc($statusLabels[$statusKey]) . '</span>';

        $statusForm = $isActive
            ? '<form action="' . esc(site_url('employees/' . $id . '/deactivate'), 'attr') . '" method="post" '
                . 'onsubmit="return confirm(\'Nonaktifkan pegawai ' . esc($employeeNo, 'attr') . '?\')">'
                . csrf_field()
                . '<button class="btn btn-sm btn-outline-warning" type="submit">Nonaktifkan</button>'
                . '</form>'
            : '<form action="' . esc(site_url('employees/' . $id . '/activate'), 'attr') . '" method="post" '
                . 'onsubmit="return confirm(\'Aktifkan kembali pegawai ' . esc($employeeNo, 'attr') . '?\')">'
                . csrf_field()
                . '<button class="btn btn-sm btn-outline-success" type="submit">Aktifkan</button>'
                . '</form>';

        $actions = '<div class="d-flex flex-wrap gap-1">'
            . '<a class="btn btn-sm btn-outline-primary" href="'
            . esc(site_url('employees/' . $id . '/edit'), 'attr') . '">Ubah</a>'
            . $statusForm
            . '</div>';

        return [
            ['text' => $employeeNo, 'class' => 'font-monospace fw-semibold'],
            ['text' => (string) ($employee['pin'] ?? ''), 'class' => 'font-monospace'],
            (string) ($employee['name'] ?? ''),
            (string) ($employee['nik'] ?? '-'),
            (string) ($employee['department_name'] ?? $employee['department_code'] ?? '-'),
            (string) ($employee['position'] ?? '-'),
            format_date(is_string($employee['join_date'] ?? null) ? $employee['join_date'] : null),
            ['html' => $statusHtml],
            ['html' => $actions],
        ];
    },
    $items,
);

$departmentOptions = array_map(
    static function (array $department) use ($departmentId): string {
        $id      = (int) ($department['id'] ?? 0);
        $label   = (string) ($department['code'] ?? '') . ' — ' . (string) ($department['name'] ?? '');
        $checked = $id === $departmentId ? ' selected' : '';

        return '<option value="' . $id . '"' . $checked . '>' . esc($label) . '</option>';
    },
    $departments,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Pegawai<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<div class="d-flex flex-wrap gap-2">
    <a class="btn btn-outline-secondary btn-sm" href="<?= site_url('employees/import') ?>">Impor CSV</a>
    <a class="btn btn-primary btn-sm" href="<?= site_url('employees/new') ?>">Tambah pegawai</a>
</div>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('employees') ?>" method="get">
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="filter-q">Cari nomor, PIN, NIK, atau nama</label>
                <input
                    class="form-control"
                    id="filter-q"
                    name="q"
                    type="search"
                    value="<?= esc($search, 'attr') ?>"
                    maxlength="150"
                >
            </div>
            <div class="col-sm-6 col-lg-2">
                <label class="form-label" for="filter-status">Status</label>
                <select class="form-select" id="filter-status" name="status">
                    <option value="">Semua status</option>
                    <option value="active"<?= $status === 'active' ? ' selected' : '' ?>>Aktif</option>
                    <option value="inactive"<?= $status === 'inactive' ? ' selected' : '' ?>>Nonaktif</option>
                </select>
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="filter-department">Departemen</label>
                <select class="form-select" id="filter-department" name="department_id">
                    <option value="0">Semua departemen</option>
                    <?= $departmentOptions === [] ? '' : implode('', $departmentOptions) ?>
                </select>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('employees') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Daftar pegawai</span>
        <span class="text-body-secondary small"><?= esc($total) ?> pegawai ditemukan</span>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['No. Pegawai', 'PIN', 'Nama', 'NIK', 'Departemen', 'Jabatan', 'Masuk', 'Status', 'Aksi'],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada pegawai yang cocok dengan filter.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
