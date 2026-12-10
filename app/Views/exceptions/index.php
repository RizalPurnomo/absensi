<?php

/**
 * Halaman daftar pengajuan exception pegawai.
 *
 * Menampilkan filter pencarian, jenis, status, dan departemen (admin/HR),
 * tabel pengajuan beserta aksi approval/penolakan, serta tautan pengelolaan
 * master jenis exception. Supervisor tidak melihat filter departemen karena
 * batas departemennya sudah dipaksa server.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5 dan docs/UI_REPORTS.md bagian 7.1.
 *
 * @var list<array<string, mixed>> $items           baris pengajuan dari service
 * @var int                        $total           jumlah pengajuan yang cocok filter
 * @var string                     $search          kata kunci aktif
 * @var int                        $typeId          ID jenis exception aktif, atau 0
 * @var string                     $status          status aktif, atau string kosong
 * @var list<array<string, mixed>> $types           pilihan jenis exception
 * @var list<array<string, mixed>> $departments     pilihan departemen
 * @var int|null                   $scopeDepartment ID departemen supervisor, atau null
 * @var bool                       $isSupervisor    true bila pengguna supervisor
 * @var \CodeIgniter\Pager\Pager   $pager           pager yang sudah diisi controller
 */
$items           = $items ?? [];
$total           = $total ?? 0;
$search          = $search ?? '';
$typeId          = $typeId ?? 0;
$status          = $status ?? '';
$types           = $types ?? [];
$departments     = $departments ?? [];
$scopeDepartment = $scopeDepartment ?? null;
$isSupervisor    = (bool) ($isSupervisor ?? false);

$statusLabels = ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'];
$statusClass  = ['pending' => 'warning', 'approved' => 'success', 'rejected' => 'danger'];

$rows = array_map(
    static function (array $exception) use ($statusLabels, $statusClass): array {
        $id             = (int) ($exception['id'] ?? 0);
        $statusKey      = (string) ($exception['status'] ?? 'pending');
        $startDate      = is_string($exception['start_date'] ?? null) ? $exception['start_date'] : null;
        $endDate        = is_string($exception['end_date'] ?? null) ? $exception['end_date'] : null;
        $startTime      = is_string($exception['start_time'] ?? null) ? $exception['start_time'] : null;
        $endTime        = is_string($exception['end_time'] ?? null) ? $exception['end_time'] : null;
        $employeeLabel  = (string) ($exception['employee_no'] ?? '') . ' &mdash; ' . (string) ($exception['employee_name'] ?? '');
        $badgeClass     = $statusClass[$statusKey] ?? 'secondary';
        $badgeLabel     = $statusLabels[$statusKey] ?? $statusKey;

        $dateText = format_date($startDate);

        if ($endDate !== null && $endDate !== $startDate) {
            $dateText .= ' s.d. ' . format_date($endDate);
        }

        $timeHtml = '<span class="text-body-secondary">Sehari</span>';

        if ($startTime !== null && $endTime !== null) {
            $timeHtml = '<span class="font-monospace">' . esc(format_time($startTime))
                . '&ndash;' . esc(format_time($endTime)) . '</span>';
        }

        $statusHtml = '<span class="badge text-bg-' . $badgeClass . '">' . esc($badgeLabel) . '</span>';

        $actions = '<div class="d-flex flex-wrap gap-1">'
            . '<a class="btn btn-sm btn-outline-primary" href="'
            . esc(site_url('exceptions/' . $id . '/edit'), 'attr') . '">Ubah</a>';

        if ($statusKey === 'pending') {
            $actions .= '<form action="' . esc(site_url('exceptions/' . $id . '/approve'), 'attr') . '" method="post" '
                . 'onsubmit="return confirm(\'Setujui pengajuan ini?\')">'
                . csrf_field()
                . '<button class="btn btn-sm btn-outline-success" type="submit">Setujui</button>'
                . '</form>'
                . '<form action="' . esc(site_url('exceptions/' . $id . '/reject'), 'attr') . '" method="post" '
                . 'onsubmit="return confirm(\'Tolak pengajuan ini?\')">'
                . csrf_field()
                . '<button class="btn btn-sm btn-outline-warning" type="submit">Tolak</button>'
                . '</form>';
        }

        $actions .= '<form action="' . esc(site_url('exceptions/' . $id . '/delete'), 'attr') . '" method="post" '
            . 'onsubmit="return confirm(\'Hapus pengajuan ini?\')">'
            . csrf_field()
            . '<button class="btn btn-sm btn-outline-danger" type="submit">Hapus</button>'
            . '</form></div>';

        return [
            ['text' => $dateText, 'class' => 'text-nowrap'],
            ['html' => $employeeLabel],
            (string) ($exception['department_name'] ?? '-'),
            ['text' => (string) ($exception['type_name'] ?? '-')],
            ['html' => $timeHtml],
            ['html' => $statusHtml],
            ['html' => $actions],
        ];
    },
    $items,
);

$typeOptions = array_map(
    static function (array $type) use ($typeId): string {
        $id    = (int) ($type['id'] ?? 0);
        $label = (string) ($type['code'] ?? '') . ' — ' . (string) ($type['name'] ?? '');

        return '<option value="' . esc((string) $id, 'attr') . '"' . ($typeId === $id ? ' selected' : '') . '>'
            . esc($label) . '</option>';
    },
    $types,
);

$departmentOptions = array_map(
    static function (array $department) use ($scopeDepartment): string {
        $id    = (int) ($department['id'] ?? 0);
        $label = (string) ($department['code'] ?? '') . ' — ' . (string) ($department['name'] ?? '');

        return '<option value="' . esc((string) $id, 'attr') . '"' . ($scopeDepartment === $id ? ' selected' : '') . '>'
            . esc($label) . '</option>';
    },
    $departments,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Exception<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<?php if (! $isSupervisor): ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('exceptions/types') ?>">Jenis exception</a>
<?php endif; ?>
<a class="btn btn-primary btn-sm" href="<?= site_url('exceptions/new') ?>">Ajukan exception</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('exceptions') ?>" method="get">
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="filter-q">Cari pegawai atau alasan</label>
                <input
                    class="form-control"
                    id="filter-q"
                    name="q"
                    type="search"
                    value="<?= esc($search, 'attr') ?>"
                    maxlength="100"
                >
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="filter-type">Jenis</label>
                <select class="form-select" id="filter-type" name="type">
                    <option value="">Semua jenis</option>
                    <?= $typeOptions === [] ? '' : implode('', $typeOptions) ?>
                </select>
            </div>
            <div class="col-sm-6 col-lg-2">
                <label class="form-label" for="filter-status">Status</label>
                <select class="form-select" id="filter-status" name="status">
                    <option value="">Semua status</option>
                    <option value="pending"<?= $status === 'pending' ? ' selected' : '' ?>>Menunggu</option>
                    <option value="approved"<?= $status === 'approved' ? ' selected' : '' ?>>Disetujui</option>
                    <option value="rejected"<?= $status === 'rejected' ? ' selected' : '' ?>>Ditolak</option>
                </select>
            </div>
            <?php if (! $isSupervisor): ?>
            <div class="col-sm-6 col-lg-2">
                <label class="form-label" for="filter-department">Departemen</label>
                <select class="form-select" id="filter-department" name="department">
                    <option value="">Semua departemen</option>
                    <?= $departmentOptions === [] ? '' : implode('', $departmentOptions) ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('exceptions') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Daftar pengajuan exception</span>
        <span class="text-body-secondary small"><?= esc($total) ?> pengajuan ditemukan</span>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['Tanggal', 'Pegawai', 'Departemen', 'Jenis', 'Jam', 'Status', 'Aksi'],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada pengajuan exception yang cocok dengan filter.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
