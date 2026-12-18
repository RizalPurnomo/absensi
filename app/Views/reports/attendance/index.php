<?php

use App\Domain\Attendance\AttendanceStatus;
use App\Domain\Attendance\PeriodRange;

/**
 * Halaman Attendance Report: detail kehadiran harian per periode.
 *
 * Seluruh nilai dari database di-escape. Kolom Keterangan sudah diturunkan
 * service sehingga view hanya memilih format tampilan; pembatasan departemen
 * supervisor diterapkan controller dan repository.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.4 dan docs/BUSINESS_RULES.md bagian 3.
 *
 * @var list<array<string, mixed>>                       $items          baris kehadiran
 * @var int                                              $total          jumlah baris yang cocok filter
 * @var string                                           $periodStart    tanggal awal periode `Y-m-d`
 * @var string                                           $periodEnd      tanggal akhir periode `Y-m-d`
 * @var bool                                             $periodInvalid  true bila periode masukan tidak valid
 * @var int|null                                         $departmentId   ID departemen terpilih, atau null
 * @var string|null                                      $departmentName nama departemen terpilih
 * @var list<int>                                        $employeeIds    daftar ID pegawai terpilih
 * @var string                                           $status         status terpilih, atau string kosong
 * @var list<array<string, mixed>>                       $departments    pilihan departemen admin/HR
 * @var list<array<string, mixed>>                       $employees      pilihan pegawai sesuai departemen
 * @var list<AttendanceStatus>                           $statuses       seluruh status kehadiran
 * @var bool                                             $isSupervisor   true bila pengguna supervisor
 * @var \CodeIgniter\Pager\Pager                         $pager          pager yang sudah diisi controller
 */
$items          = $items ?? [];
$total          = $total ?? 0;
$periodStart    = $periodStart ?? '';
$periodEnd      = $periodEnd ?? '';
$periodInvalid  = $periodInvalid ?? false;
$departmentId   = $departmentId ?? null;
$departmentName = $departmentName ?? null;
$employeeIds    = array_map(static fn (mixed $id): string => (string) $id, $employeeIds ?? []);
$status         = $status ?? '';
$departments    = $departments ?? [];
$employees      = $employees ?? [];
$statuses       = $statuses ?? [];
$isSupervisor   = $isSupervisor ?? false;

$departmentOptions = array_map(
    static function (array $department) use ($departmentId): string {
        $id = (int) ($department['id'] ?? 0);

        return '<option value="' . esc((string) $id, 'attr') . '"'
            . ($departmentId === $id ? ' selected' : '') . '>'
            . esc((string) ($department['code'] ?? '') . ' - ' . (string) ($department['name'] ?? ''))
            . '</option>';
    },
    $departments,
);

$employeeDropdownOptions = array_map(
    static fn (array $employee): array => [
        'value' => (string) ($employee['id'] ?? ''),
        'label' => (string) ($employee['employee_no'] ?? '') . ' - ' . (string) ($employee['name'] ?? ''),
    ],
    $employees,
);

$statusOptions = array_map(
    static fn (AttendanceStatus $item): string => '<option value="' . esc($item->value, 'attr') . '"'
        . ($status === $item->value ? ' selected' : '') . '>'
        . esc($item->label()) . '</option>',
    $statuses,
);

$statusBadge = static fn (string $value): string => match ($value) {
    AttendanceStatus::Present->value    => 'success',
    AttendanceStatus::Absent->value     => 'danger',
    AttendanceStatus::Incomplete->value => 'warning',
    AttendanceStatus::Holiday->value    => 'info',
    AttendanceStatus::DayOff->value     => 'secondary',
    AttendanceStatus::Exception->value  => 'primary',
    AttendanceStatus::Pending->value    => 'warning',
    default                             => 'secondary',
};

$rows = array_map(
    static function (array $row) use ($statusBadge): array {
        $statusValue = (string) ($row['status'] ?? '');
        $statusLabel = AttendanceStatus::tryFrom($statusValue)?->label() ?? $statusValue;
        $description = trim((string) ($row['description'] ?? ''));

        return [
            ['text' => format_date(is_string($row['work_date'] ?? null) ? $row['work_date'] : null), 'class' => 'text-nowrap'],
            (string) ($row['employee_no'] ?? ''),
            (string) ($row['employee_name'] ?? ''),
            (string) ($row['department_name'] ?? '-'),
            (string) ($row['shift_code'] ?? '-'),
            ['text' => format_time(is_string($row['first_in'] ?? null) ? $row['first_in'] : null), 'class' => 'text-nowrap'],
            ['text' => format_time(is_string($row['last_out'] ?? null) ? $row['last_out'] : null), 'class' => 'text-nowrap'],
            ['html' => '<span class="badge text-bg-' . $statusBadge($statusValue) . '">'
                . esc($statusLabel) . '</span>'],
            $description === '' ? '-' : $description,
            (string) (int) ($row['late_minutes'] ?? 0),
            (string) (int) ($row['early_leave_minutes'] ?? 0),
            format_duration((int) ($row['work_minutes'] ?? 0)),
            format_duration((int) ($row['overtime_minutes'] ?? 0)),
        ];
    },
    $items,
);

$periodLabel = format_date($periodStart) . ' s.d. ' . format_date($periodEnd);

$exportQuery = http_build_query(array_filter(
    [
        'period_start' => $periodStart,
        'period_end'   => $periodEnd,
        'department'   => $departmentId,
        'employees'    => $employeeIds === [] ? null : $employeeIds,
        'status'       => $status,
    ],
    static fn (mixed $value): bool => $value !== null && $value !== '',
));
$exportUrl = site_url('reports/attendance/export') . ($exportQuery === '' ? '' : '?' . $exportQuery);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Attendance Report<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php if ($periodInvalid): ?>
    <div class="alert alert-warning">
        Periode tidak valid atau melebihi <?= esc((string) PeriodRange::MAX_DAYS) ?> hari.
        Menampilkan bulan berjalan: <strong><?= esc($periodLabel) ?></strong>.
    </div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('reports/attendance') ?>" method="get">
            <div class="col-sm-4 col-lg-2">
                <label class="form-label" for="period-start">Periode mulai <span class="text-danger">*</span></label>
                <input class="form-control" id="period-start" name="period_start" type="date"
                       value="<?= esc($periodStart, 'attr') ?>" required>
            </div>
            <div class="col-sm-4 col-lg-2">
                <label class="form-label" for="period-end">Periode selesai <span class="text-danger">*</span></label>
                <input class="form-control" id="period-end" name="period_end" type="date"
                       value="<?= esc($periodEnd, 'attr') ?>" required>
            </div>
            <div class="col-sm-4 col-lg-3">
                <label class="form-label" for="filter-department">Departemen</label>
                <?php if ($isSupervisor): ?>
                    <input class="form-control" id="filter-department" type="text"
                           value="<?= esc($departmentName ?? 'Tidak ada departemen') ?>" disabled>
                <?php else: ?>
                    <select class="form-select" id="filter-department" name="department">
                        <option value="">Semua departemen</option>
                        <?= $departmentOptions === [] ? '' : implode('', $departmentOptions) ?>
                    </select>
                <?php endif; ?>
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="filter-employee">Pegawai</label>
                <?= view('components/multi_select_dropdown', [
                    'id'                => 'filter-employee',
                    'name'              => 'employees[]',
                    'placeholder'       => 'Semua pegawai',
                    'searchPlaceholder' => 'Ketik nama atau No. pegawai...',
                    'emptyMessage'      => 'Belum ada pegawai pada departemen ini.',
                    'options'           => $employeeDropdownOptions,
                    'selectedValues'    => $employeeIds,
                ]) ?>
            </div>
            <div class="col-sm-3 col-lg-2">
                <label class="form-label" for="filter-status">Status</label>
                <select class="form-select" id="filter-status" name="status">
                    <option value="">Semua status</option>
                    <?= $statusOptions === [] ? '' : implode('', $statusOptions) ?>
                </select>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('reports/attendance') ?>">Reset</a>
            </div>
        </form>
        <p class="small text-body-secondary mb-0 mt-2">
            Periode maksimum <?= esc((string) PeriodRange::MAX_DAYS) ?> hari.
            Periode aktif: <strong><?= esc($periodLabel) ?></strong>.
        </p>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Kehadiran <?= esc($periodLabel) ?></span>
        <div class="d-flex align-items-center gap-3">
            <span class="text-body-secondary small"><?= esc((string) $total) ?> baris ditemukan</span>
            <a class="btn btn-sm btn-outline-success" href="<?= esc($exportUrl) ?>">Export CSV</a>
        </div>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => [
                'Tanggal',
                'No. Pegawai',
                'Nama',
                'Departemen',
                'Shift',
                'Jam Masuk',
                'Jam Pulang',
                'Status',
                'Keterangan',
                'Terlambat (menit)',
                'Pulang Cepat (menit)',
                'Durasi Kerja (jam:menit)',
                'Lembur (jam:menit)',
            ],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada baris kehadiran yang cocok dengan filter pada periode tersebut.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script type="module" src="<?= esc(base_url('assets/js/multi-select-dropdown.js'), 'attr') ?>"></script>
<?= $this->endSection() ?>
