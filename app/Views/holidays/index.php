<?php

use App\Domain\Holiday\HolidayType;

/**
 * Halaman daftar kalender libur.
 *
 * Menampilkan pencarian, filter jenis/lingkup/tahun, tabel hari libur, serta
 * aksi ubah/hapus. Seluruh nilai dari database di-escape oleh komponen tabel;
 * HTML tombol aksi dibuat di sini karena tepercaya.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-3 dan docs/UI_REPORTS.md A7.1.
 *
 * @var list<array<string, mixed>> $items       baris hari libur dari service
 * @var int                        $total       jumlah hari libur yang cocok filter
 * @var string                     $search      kata kunci aktif
 * @var string                     $type        filter jenis aktif
 * @var string                     $scope       filter lingkup aktif
 * @var int|null                   $year        filter tahun aktif
 * @var list<array<string, mixed>> $departments pilihan departemen
 * @var \CodeIgniter\Pager\Pager   $pager       pager yang sudah diisi controller
 */
$items       = $items ?? [];
$total       = $total ?? 0;
$search      = $search ?? '';
$type        = $type ?? '';
$scope       = $scope ?? '';
$year        = $year ?? null;
$departments = $departments ?? [];

$typeLabels = [
    HolidayType::National->value   => HolidayType::National->label(),
    HolidayType::JointLeave->value => HolidayType::JointLeave->label(),
    HolidayType::Company->value    => HolidayType::Company->label(),
];
$typeClass = [
    HolidayType::National->value   => 'danger',
    HolidayType::JointLeave->value => 'warning',
    HolidayType::Company->value    => 'info',
];

$rows = array_map(
    static function (array $holiday) use ($typeLabels, $typeClass): array {
        $id   = (int) ($holiday['id'] ?? 0);
        $name = (string) ($holiday['name'] ?? '');
        $typeKey = (string) ($holiday['type'] ?? '');
        $badgeClass = $typeClass[$typeKey] ?? 'secondary';
        $badgeLabel = $typeLabels[$typeKey] ?? $typeKey;

        $scopeLabel = $holiday['department_id'] === null
            ? 'Semua departemen'
            : (string) ($holiday['department_name'] ?? $holiday['department_code'] ?? '-');

        $actions = '<div class="d-flex flex-wrap gap-1">'
            . '<a class="btn btn-sm btn-outline-primary" href="'
            . esc(site_url('holidays/' . $id . '/edit'), 'attr') . '">Ubah</a>'
            . '<form action="' . esc(site_url('holidays/' . $id . '/delete'), 'attr') . '" method="post" '
            . 'onsubmit="return confirm(\'Hapus hari libur ' . esc($name, 'attr') . '?\')">'
            . csrf_field()
            . '<button class="btn btn-sm btn-outline-danger" type="submit">Hapus</button>'
            . '</form></div>';

        return [
            ['text' => format_date(is_string($holiday['holiday_date'] ?? null) ? $holiday['holiday_date'] : null), 'class' => 'text-nowrap'],
            (string) $name,
            ['html' => '<span class="badge text-bg-' . $badgeClass . '">' . esc($badgeLabel) . '</span>'],
            $scopeLabel,
            ['html' => $actions],
        ];
    },
    $items,
);

$typeOptions = array_map(
    static fn (HolidayType $holidayType): string => '<option value="' . esc($holidayType->value, 'attr') . '"'
        . ($type === $holidayType->value ? ' selected' : '') . '>'
        . esc($holidayType->label()) . '</option>',
    HolidayType::cases(),
);

$scopeOptions = array_map(
    static function (array $department) use ($scope): string {
        $id = (string) (int) ($department['id'] ?? 0);
        $label = (string) ($department['code'] ?? '') . ' — ' . (string) ($department['name'] ?? '');

        return '<option value="' . esc($id, 'attr') . '"' . ($scope === $id ? ' selected' : '') . '>'
            . esc($label) . '</option>';
    },
    $departments,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Kalender Libur<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-primary btn-sm" href="<?= site_url('holidays/new') ?>">Tambah hari libur</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('holidays') ?>" method="get">
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="filter-q">Cari nama</label>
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
                <label class="form-label" for="filter-type">Jenis</label>
                <select class="form-select" id="filter-type" name="type">
                    <option value="">Semua jenis</option>
                    <?= $typeOptions === [] ? '' : implode('', $typeOptions) ?>
                </select>
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="filter-scope">Lingkup</label>
                <select class="form-select" id="filter-scope" name="scope">
                    <option value="">Semua lingkup</option>
                    <option value="global"<?= $scope === 'global' ? ' selected' : '' ?>>Semua departemen</option>
                    <?= $scopeOptions === [] ? '' : implode('', $scopeOptions) ?>
                </select>
            </div>
            <div class="col-sm-4 col-lg-2">
                <label class="form-label" for="filter-year">Tahun</label>
                <input
                    class="form-control"
                    id="filter-year"
                    name="year"
                    type="number"
                    min="1900"
                    max="2100"
                    step="1"
                    value="<?= $year === null ? '' : esc($year, 'attr') ?>"
                    placeholder="Semua"
                >
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('holidays') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Daftar hari libur</span>
        <span class="text-body-secondary small"><?= esc($total) ?> hari libur ditemukan</span>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['Tanggal', 'Nama', 'Jenis', 'Lingkup', 'Aksi'],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada hari libur yang cocok dengan filter.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
