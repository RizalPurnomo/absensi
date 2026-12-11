<?php

/**
 * Halaman daftar pola jadwal mingguan dan rotasi.
 *
 * Menampilkan pencarian, filter departemen, tabel pola, serta aksi ubah/hapus.
 * Seluruh nilai dari database di-escape oleh komponen tabel; HTML tombol aksi
 * dibuat di sini karena tepercaya.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-2 dan docs/UI_REPORTS.md bagian 7.3.
 *
 * @var list<array<string, mixed>> $items        baris pola dari service
 * @var int                        $total        jumlah pola yang cocok filter
 * @var string                     $search       kata kunci aktif
 * @var int|null                   $departmentId filter departemen aktif
 * @var list<array<string, mixed>> $departments  pilihan departemen
 * @var \CodeIgniter\Pager\Pager   $pager        pager yang sudah diisi controller
 */
$items        = $items ?? [];
$total        = $total ?? 0;
$search       = $search ?? '';
$departmentId = $departmentId ?? null;
$departments  = $departments ?? [];
$filterDepartment = $departmentId !== null && $departmentId > 0 ? (string) $departmentId : '';

$rows = array_map(
    static function (array $pattern): array {
        $id        = (int) ($pattern['id'] ?? 0);
        $name      = (string) ($pattern['employee_name'] ?? '');
        $employeeNo = (string) ($pattern['employee_no'] ?? '');
        $department = (string) ($pattern['department_name'] ?? $pattern['department_code'] ?? '-');
        $start      = format_date(is_string($pattern['effective_from'] ?? null) ? $pattern['effective_from'] : null);
        $end        = $pattern['effective_to'] === null
            ? 'Tanpa batas'
            : format_date(is_string($pattern['effective_to']) ? $pattern['effective_to'] : null);
        $cycleLabel = (string) ($pattern['cycle_label'] ?? '');
        $working    = (int) ($pattern['working_days'] ?? 0);
        $off        = (int) ($pattern['off_days'] ?? 0);
        $employeeStatus = (string) ($pattern['employee_status'] ?? '');

        $employeeCell = '<span class="d-block fw-semibold">' . esc($name) . '</span>'
            . '<span class="d-block small text-body-secondary">' . esc($employeeNo) . '</span>';

        if ($employeeStatus !== 'active') {
            $employeeCell .= ' <span class="badge text-bg-secondary">Nonaktif</span>';
        }

        $actions = '<div class="d-flex flex-wrap gap-1">'
            . '<a class="btn btn-sm btn-outline-primary" href="'
            . esc(site_url('schedules/patterns/' . $id . '/edit'), 'attr') . '">Ubah</a>'
            . '<form action="' . esc(site_url('schedules/patterns/' . $id . '/delete'), 'attr') . '" method="post" '
            . 'onsubmit="return confirm(\'Hapus pola jadwal ' . esc($name, 'attr') . '?\')">'
            . csrf_field()
            . '<button class="btn btn-sm btn-outline-danger" type="submit">Hapus</button>'
            . '</form></div>';

        return [
            ['html' => $employeeCell],
            $department,
            ['text' => $start, 'class' => 'text-nowrap'],
            ['text' => $end, 'class' => 'text-nowrap'],
            $cycleLabel,
            ['text' => $working . ' kerja / ' . $off . ' off', 'class' => 'text-nowrap'],
            ['html' => $actions],
        ];
    },
    $items,
);

$departmentOptions = array_map(
    static function (array $department) use ($filterDepartment): string {
        $id    = (string) (int) ($department['id'] ?? 0);
        $label = (string) ($department['code'] ?? '') . ' - ' . (string) ($department['name'] ?? '');

        return '<option value="' . esc($id, 'attr') . '"' . ($filterDepartment === $id ? ' selected' : '') . '>'
            . esc($label) . '</option>';
    },
    $departments,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Pola Jadwal<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<div class="d-flex flex-wrap gap-1">
    <a class="btn btn-outline-secondary btn-sm" href="<?= site_url('schedules') ?>">Grid jadwal</a>
    <a class="btn btn-primary btn-sm" href="<?= site_url('schedules/patterns/new') ?>">Tambah pola</a>
</div>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('schedules/patterns') ?>" method="get">
            <div class="col-sm-6 col-lg-4">
                <label class="form-label" for="filter-q">Cari pegawai</label>
                <input
                    class="form-control"
                    id="filter-q"
                    name="q"
                    type="search"
                    value="<?= esc($search, 'attr') ?>"
                    maxlength="150"
                >
            </div>
            <div class="col-sm-6 col-lg-4">
                <label class="form-label" for="filter-department">Departemen</label>
                <select class="form-select" id="filter-department" name="department">
                    <option value="">Semua departemen</option>
                    <?= $departmentOptions === [] ? '' : implode('', $departmentOptions) ?>
                </select>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('schedules/patterns') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Daftar pola</span>
        <span class="text-body-secondary small"><?= esc($total) ?> pola ditemukan</span>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['Pegawai', 'Departemen', 'Mulai', 'Selesai', 'Siklus', 'Hari', 'Aksi'],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada pola jadwal yang cocok dengan filter.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
