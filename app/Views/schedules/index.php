<?php

/**
 * Halaman grid jadwal bulanan.
 *
 * Menampilkan filter bulan/departemen, form penugasan tunggal maupun massal
 * (hanya admin/HR), dan tabel pegawai x tanggal. Sel jadwal menautkan ke form
 * yang sudah terisi pegawai dan tanggal tersebut. Supervisor hanya melihat
 * grid departemennya tanpa form penugasan.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-1 dan docs/UI_REPORTS.md bagian 7.1/7.3.
 *
 * @var array<string, mixed>       $grid                data grid dari service
 * @var int|null                   $departmentId        departemen terpilih
 * @var list<array<string, mixed>> $departments         pilihan departemen
 * @var list<array<string, mixed>> $shifts              pilihan shift aktif
 * @var list<array<string, mixed>> $employeeOptions     pilihan pegawai aktif
 * @var list<int>                  $selectedEmployeeIds pegawai yang dipilih dari tautan sel
 * @var string                     $dateFrom            tanggal awal terisi
 * @var string                     $dateTo              tanggal akhir terisi
 * @var bool                       $canEdit             true untuk admin/HR
 * @var bool                       $isSupervisor        true untuk supervisor
 */

$grid                = $grid ?? ['month' => '', 'days' => [], 'employees' => [], 'departments' => [], 'shifts' => []];
$departmentId        = $departmentId ?? null;
$departments         = $departments ?? [];
$shifts              = $shifts ?? [];
$employeeOptions     = $employeeOptions ?? [];
$selectedEmployeeIds = $selectedEmployeeIds ?? [];
$dateFrom            = $dateFrom ?? '';
$dateTo              = $dateTo ?? '';
$canEdit             = (bool) ($canEdit ?? false);
$isSupervisor        = (bool) ($isSupervisor ?? false);

$days      = is_array($grid['days'] ?? null) ? $grid['days'] : [];
$employees = is_array($grid['employees'] ?? null) ? $grid['employees'] : [];
$month     = (string) ($grid['month'] ?? '');

$monthNames = [
    1  => 'Januari',
    2  => 'Februari',
    3  => 'Maret',
    4  => 'April',
    5  => 'Mei',
    6  => 'Juni',
    7  => 'Juli',
    8  => 'Agustus',
    9  => 'September',
    10 => 'Oktober',
    11 => 'November',
    12 => 'Desember',
];
$monthNumber = (int) substr($month, 5, 2);
$monthLabel  = ($monthNames[$monthNumber] ?? $month) . ' ' . substr($month, 0, 4);

$previousMonth = (string) ($grid['previous_month'] ?? '');
$nextMonth     = (string) ($grid['next_month'] ?? '');

$filterMonth = $month;
$filterDepartment = $departmentId !== null && $departmentId > 0 ? (string) $departmentId : '';

$selectedEmployees = old('employee_ids', $selectedEmployeeIds);

if (! is_array($selectedEmployees)) {
    $selectedEmployees = [];
}

$selectedEmployees = array_map(static fn (mixed $id): int => (int) $id, $selectedEmployees);
$selectedEmployees = array_values(array_filter($selectedEmployees, static fn (int $id): bool => $id > 0));

$shiftValue = (string) old('shift_id', $shifts === [] ? 'off' : (string) ($shifts[0]['id'] ?? 'off'));
$override   = (string) old('override_holiday', '0') === '1';
$formFrom   = (string) old('date_from', $dateFrom);
$formTo     = (string) old('date_to', $dateTo);
$formDept   = (string) old('department_id', $filterDepartment);

$baseParams = ['month' => $month];

if ($filterDepartment !== '') {
    $baseParams['department'] = $filterDepartment;
}

$baseUrl = site_url('schedules') . '?' . http_build_query($baseParams);
$shiftLabels = array_map(
    static function (array $shift): array {
        $code = (string) ($shift['code'] ?? '');
        $name = (string) ($shift['name'] ?? '');
        $start = format_time(is_string($shift['start_time'] ?? null) ? $shift['start_time'] : null);
        $end   = format_time(is_string($shift['end_time'] ?? null) ? $shift['end_time'] : null);

        return [
            'id'    => (int) ($shift['id'] ?? 0),
            'label' => $code . ' - ' . $name . ' (' . $start . '-' . $end . ')',
        ];
    },
    $shifts,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Jadwal Pegawai<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<div class="d-flex flex-wrap align-items-center gap-1">
    <a class="btn btn-outline-secondary btn-sm" href="<?= esc(site_url('schedules?month=' . rawurlencode($previousMonth) . ($filterDepartment !== '' ? '&department=' . rawurlencode($filterDepartment) : '')), 'attr') ?>" aria-label="Bulan sebelumnya">&laquo;</a>
    <span class="fw-semibold px-2"><?= esc($monthLabel) ?></span>
    <a class="btn btn-outline-secondary btn-sm" href="<?= esc(site_url('schedules?month=' . rawurlencode($nextMonth) . ($filterDepartment !== '' ? '&department=' . rawurlencode($filterDepartment) : '')), 'attr') ?>" aria-label="Bulan berikutnya">&raquo;</a>

    <?php if ($canEdit): ?>
        <a class="btn btn-outline-primary btn-sm ms-2" href="<?= site_url('schedules/patterns') ?>">Pola jadwal</a>
        <form class="d-inline" action="<?= site_url('schedules/generate') ?>" method="post" onsubmit="return confirm('Buat jadwal bulan ini dari pola? Jadwal manual tidak akan ditimpa.')">
            <?= csrf_field() ?>
            <input type="hidden" name="month" value="<?= esc($month, 'attr') ?>">
            <input type="hidden" name="department_id" value="<?= esc($filterDepartment, 'attr') ?>">
            <button class="btn btn-primary btn-sm" type="submit">Generate dari Pola</button>
        </form>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('schedules') ?>" method="get">
            <div class="col-sm-4 col-lg-3">
                <label class="form-label" for="filter-month">Bulan</label>
                <input class="form-control" id="filter-month" name="month" type="month" value="<?= esc($filterMonth, 'attr') ?>" required>
            </div>
            <?php if (! $isSupervisor): ?>
                <div class="col-sm-5 col-lg-4">
                    <label class="form-label" for="filter-department">Departemen</label>
                    <select class="form-select" id="filter-department" name="department">
                        <option value="">Semua departemen</option>
                        <?php foreach ($departments as $department): ?>
                            <?php $optionId = (int) ($department['id'] ?? 0); ?>
                            <option value="<?= esc($optionId, 'attr') ?>"<?= $filterDepartment === (string) $optionId ? ' selected' : '' ?>>
                                <?= esc((string) ($department['name'] ?? '')) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('schedules') ?>">Bulan ini</a>
            </div>
        </form>
    </div>
</div>

<?php if ($canEdit): ?>
    <div class="card shadow-sm mb-3">
        <div class="card-header fw-semibold">Penugasan shift</div>
        <div class="card-body">
            <form action="<?= site_url('schedules') ?>" method="post" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="month" value="<?= esc($month, 'attr') ?>">

                <div class="row g-3">
                    <div class="col-lg-4">
                        <label class="form-label" for="assign-department">Departemen</label>
                        <select class="form-select" id="assign-department" name="department_id">
                            <option value="">Pilih departemen untuk penugasan massal</option>
                            <?php foreach ($departments as $department): ?>
                                <?php $optionId = (int) ($department['id'] ?? 0); ?>
                                <option value="<?= esc($optionId, 'attr') ?>"<?= $formDept === (string) $optionId ? ' selected' : '' ?>>
                                    <?= esc((string) ($department['name'] ?? '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Kosongkan pilihan pegawai di bawah untuk menugaskan seluruh pegawai aktif pada departemen ini.</div>
                    </div>

                    <div class="col-lg-8">
                        <label class="form-label" for="assign-employees">Pegawai</label>
                        <select class="form-select" id="assign-employees" name="employee_ids[]" multiple size="5">
                            <?php foreach ($employeeOptions as $employee): ?>
                                <?php $employeeId = (int) ($employee['id'] ?? 0); ?>
                                <option value="<?= esc($employeeId, 'attr') ?>"<?= in_array($employeeId, $selectedEmployees, true) ? ' selected' : '' ?>>
                                    <?= esc((string) ($employee['employee_no'] ?? '')) ?> -
                                    <?= esc((string) ($employee['name'] ?? '')) ?>
                                    (<?= esc((string) ($employee['department_code'] ?? '')) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Gunakan Ctrl/Cmd untuk memilih lebih dari satu pegawai.</div>
                    </div>

                    <div class="col-sm-6 col-lg-2">
                        <label class="form-label" for="assign-from">Dari tanggal</label>
                        <input class="form-control" id="assign-from" name="date_from" type="date" value="<?= esc($formFrom, 'attr') ?>" required>
                    </div>

                    <div class="col-sm-6 col-lg-2">
                        <label class="form-label" for="assign-to">Sampai tanggal</label>
                        <input class="form-control" id="assign-to" name="date_to" type="date" value="<?= esc($formTo, 'attr') ?>" required>
                    </div>

                    <div class="col-sm-8 col-lg-4">
                        <label class="form-label" for="assign-shift">Shift</label>
                        <select class="form-select" id="assign-shift" name="shift_id">
                            <option value="off"<?= $shiftValue === 'off' ? ' selected' : '' ?>>OFF (tanpa shift)</option>
                            <?php foreach ($shiftLabels as $shift): ?>
                                <option value="<?= esc($shift['id'], 'attr') ?>"<?= $shiftValue === (string) $shift['id'] ? ' selected' : '' ?>>
                                    <?= esc($shift['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-sm-4 col-lg-3 d-flex align-items-end">
                        <div class="form-check mb-2">
                            <input class="form-check-input" id="assign-override" name="override_holiday" type="checkbox" value="1"<?= $override ? ' checked' : '' ?>>
                            <label class="form-check-label" for="assign-override">Tetap bekerja pada hari libur</label>
                        </div>
                    </div>

                    <div class="col-12">
                        <button class="btn btn-primary" type="submit">Simpan jadwal</button>
                        <span class="text-body-secondary small ms-2">Hanya sel yang berubah yang ditulis dan masuk antrian hitung ulang.</span>
                    </div>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">
            Grid jadwal
            <?php if ($isSupervisor): ?>
                <span class="badge text-bg-info ms-1">Hanya lihat</span>
            <?php endif; ?>
        </span>
        <span class="text-body-secondary small"><?= esc(count($employees)) ?> pegawai</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-bordered align-middle mb-0 schedule-grid">
                <thead class="table-light">
                    <tr>
                        <th class="schedule-employee" scope="col">Pegawai</th>
                        <?php foreach ($days as $day): ?>
                            <th class="schedule-cell<?= $day['is_weekend'] ? ' schedule-weekend' : '' ?>" scope="col">
                                <span class="d-block small text-body-secondary"><?= esc((string) $day['weekday_label']) ?></span>
                                <?= esc((string) $day['day']) ?>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($employees === []): ?>
                        <tr>
                            <td class="text-center text-body-secondary py-4" colspan="<?= count($days) + 1 ?>">
                                Tidak ada pegawai aktif yang cocok dengan filter.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($employees as $employee): ?>
                            <?php
                            $employeeId = (int) ($employee['id'] ?? 0);
                            $employeeLabel = (string) ($employee['employee_no'] ?? '') . ' - ' . (string) ($employee['name'] ?? '');
                            ?>
                            <tr>
                                <th class="schedule-employee" scope="row">
                                    <span class="d-block fw-semibold"><?= esc((string) ($employee['name'] ?? '')) ?></span>
                                    <span class="d-block small text-body-secondary">
                                        <?= esc((string) ($employee['employee_no'] ?? '')) ?>
                                        &middot; <?= esc((string) ($employee['department_code'] ?? '')) ?>
                                    </span>
                                </th>
                                <?php foreach ($days as $day): ?>
                                    <?php
                                    $cell     = $employee['cells'][$day['date']] ?? null;
                                    $isOff    = ! is_array($cell) || $cell['shift_id'] === null;
                                    $shiftCode = $isOff ? 'OFF' : (string) ($cell['shift_code'] ?? '?');
                                    $badgeClass = $isOff ? 'text-bg-secondary' : 'text-bg-primary';
                                    $hasOverride = is_array($cell) && ! $isOff && (bool) ($cell['override_holiday'] ?? false);

                                    $content = '<span class="badge ' . $badgeClass . '">' . esc($shiftCode) . '</span>';

                                    if ($hasOverride) {
                                        $content .= '<span class="schedule-override" title="Bekerja pada hari libur">*</span>';
                                    }

                                    if ($canEdit) {
                                        $cellUrl = $baseUrl . '&employee=' . $employeeId . '&date=' . rawurlencode((string) $day['date']);
                                        $content = '<a class="schedule-cell-link" href="' . esc($cellUrl, 'attr') . '"'
                                            . ' title="Atur jadwal ' . esc($employeeLabel, 'attr') . ' tanggal ' . esc((string) $day['date'], 'attr') . '">'
                                            . $content . '</a>';
                                    }
                                    ?>
                                    <td class="schedule-cell<?= $day['is_weekend'] ? ' schedule-weekend' : '' ?>">
                                        <?= $content ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer bg-white small text-body-secondary">
        OFF berarti pegawai tidak memiliki shift pada tanggal tersebut. Tanda * menandakan jadwal tetap bekerja pada hari libur.
    </div>
</div>
<?= $this->endSection() ?>
