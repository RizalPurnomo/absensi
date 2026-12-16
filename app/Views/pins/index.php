<?php

/**
 * Halaman PIN mesin yang belum terhubung ke pegawai.
 *
 * Menampilkan PIN hasil pengelompokan `raw_logs` yang masih `employee_id`
 * NULL, ringkasan tap, dan form untuk menghubungkan seluruh log lama PIN
 * tersebut ke satu pegawai. Seluruh data dari database di-escape; HTML form
 * aksi dibuat di sini karena tepercaya.
 *
 * Aturan bisnis: docs/TASKS.md T-008 dan docs/UI_REPORTS.md A7.2.
 *
 * @var list<array<string, mixed>> $items     ringkasan per PIN dari service
 * @var int                        $total     jumlah PIN belum terdaftar
 * @var string                     $search    kata kunci PIN aktif
 * @var list<array<string, mixed>> $employees pegawai yang dapat dipilih
 * @var \CodeIgniter\Pager\Pager   $pager     pager yang sudah diisi controller
 */
$items     = $items ?? [];
$total     = $total ?? 0;
$search    = $search ?? '';
$employees = $employees ?? [];
$hasEmployees = $employees !== [];

$employeeOptions = array_map(
    static function (array $employee): string {
        $label = (string) ($employee['name'] ?? '')
            . ' (' . (string) ($employee['employee_no'] ?? '') . ')'
            . ' - PIN ' . (string) ($employee['pin'] ?? '');

        if ((string) ($employee['status'] ?? '') !== 'active') {
            $label .= ' [nonaktif]';
        }

        return '<option value="' . (int) ($employee['id'] ?? 0) . '">' . esc($label) . '</option>';
    },
    $employees,
);
$employeeOptionsHtml = implode('', $employeeOptions);

$rows = array_map(
    static function (array $pin) use ($employeeOptionsHtml, $hasEmployees): array {
        $pinValue = (string) ($pin['pin'] ?? '');

        $action = $hasEmployees
            ? ['html' => '<form class="d-flex flex-wrap gap-2" action="'
                . esc(site_url('devices/unmapped-pins/map'), 'attr') . '" method="post">'
                . csrf_field()
                . '<input type="hidden" name="pin" value="' . esc($pinValue, 'attr') . '">'
                . '<select class="form-select form-select-sm w-auto" name="employee_id" required '
                . 'aria-label="Pegawai untuk PIN ' . esc($pinValue, 'attr') . '">'
                . '<option value="">Pilih pegawai</option>' . $employeeOptionsHtml . '</select>'
                . '<button class="btn btn-sm btn-primary" type="submit">Hubungkan</button>'
                . '</form>']
            : ['text' => 'Belum ada pegawai yang dapat dipilih.'];

        return [
            ['text' => $pinValue, 'class' => 'font-monospace fw-semibold'],
            (string) (int) ($pin['tap_count'] ?? 0),
            format_date(is_string($pin['first_tap'] ?? null) ? $pin['first_tap'] : null, 'd-m-Y H:i'),
            format_date(is_string($pin['last_tap'] ?? null) ? $pin['last_tap'] : null, 'd-m-Y H:i'),
            (string) (int) ($pin['device_count'] ?? 0),
            $action,
        ];
    },
    $items,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>PIN Belum Terdaftar<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('devices') ?>">Kembali ke device</a>
<a class="btn btn-outline-primary btn-sm" href="<?= site_url('devices/users') ?>">Pegawai mesin</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php if (! $hasEmployees): ?>
    <div class="alert alert-warning" role="alert">
        Belum ada pegawai yang dapat dihubungkan. Tambahkan pegawai terlebih dahulu melalui menu Pegawai.
    </div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('devices/unmapped-pins') ?>" method="get">
            <div class="col-sm-6 col-lg-4">
                <label class="form-label" for="filter-pin">Cari PIN</label>
                <input
                    class="form-control"
                    id="filter-pin"
                    name="q"
                    type="search"
                    value="<?= esc($search, 'attr') ?>"
                    maxlength="20"
                >
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('devices/unmapped-pins') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">PIN belum terhubung</span>
        <span class="text-body-secondary small"><?= esc($total) ?> PIN ditemukan</span>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['PIN', 'Jumlah tap', 'Tap pertama', 'Tap terakhir', 'Jumlah mesin', 'Hubungkan ke pegawai'],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada PIN yang belum terdaftar.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
