<?php

/**
 * Halaman grid jadwal bulanan.
 *
 * Menampilkan filter bulan/departemen, palet kuas shift (paint), penugasan
 * massal (admin/HR), dan tabel pegawai x tanggal. Klik sel pada mode kuas
 * menyimpan jadwal via AJAX (CSRF). Header tanggal merah menandai akhir pekan
 * atau libur yang berlaku. Indikator kecil menampilkan status kehadiran dari
 * attendance_daily.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-1, docs/BUSINESS_RULES.md §3, §5, dan
 * docs/UI_REPORTS.md §7.3.
 *
 * @var array<string, mixed>       $grid                data grid dari service
 * @var int|null                   $departmentId        departemen terpilih
 * @var list<array<string, mixed>> $departments         pilihan departemen
 * @var list<array<string, mixed>> $shifts              pilihan shift aktif
 * @var list<string>               $holidayDates        tanggal libur berlaku pada bulan
 * @var array{global: list<string>, by_department: array<int, list<string>>} $holidayScope lingkup libur global dan per departemen
 * @var array<int, array<string, array<string, mixed>>> $indicators indikator kehadiran per pegawai-tanggal
 * @var list<array<string, mixed>> $employeeOptions     pilihan pegawai aktif
 * @var list<int>                  $selectedEmployeeIds pegawai yang dipilih dari tautan sel
 * @var string                     $dateFrom            tanggal awal terisi
 * @var string                     $dateTo              tanggal akhir terisi
 * @var bool                       $canEdit             true untuk admin/HR
 * @var bool                       $isSupervisor        true untuk supervisor
 */

$grid                = $grid ?? [];
$departmentId        = $departmentId ?? null;
$departments         = $departments ?? [];
$shifts              = $shifts ?? [];
$holidayDates        = $holidayDates ?? [];
$holidayScope        = is_array($holidayScope ?? null) ? $holidayScope : ['global' => [], 'by_department' => []];
$indicators          = $indicators ?? [];
$employeeOptions     = $employeeOptions ?? [];
$selectedEmployeeIds = $selectedEmployeeIds ?? [];
$dateFrom            = $dateFrom ?? '';
$dateTo              = $dateTo ?? '';
$canEdit             = (bool) ($canEdit ?? false);
$isSupervisor        = (bool) ($isSupervisor ?? false);
$days                = is_array($grid['days'] ?? null) ? $grid['days'] : [];
$employees           = is_array($grid['employees'] ?? null) ? $grid['employees'] : [];
$month               = (string) ($grid['month'] ?? '');
$monthStart          = (string) ($grid['month_start'] ?? '');
$monthEnd            = (string) ($grid['month_end'] ?? '');
$previousMonth       = (string) ($grid['previous_month'] ?? '');
$nextMonth           = (string) ($grid['next_month'] ?? '');
$holidayLookup       = array_fill_keys($holidayDates, true);
$holidayGlobal       = array_fill_keys(is_array($holidayScope['global'] ?? null) ? $holidayScope['global'] : [], true);
$holidayByDept       = [];
foreach (is_array($holidayScope['by_department'] ?? null) ? $holidayScope['by_department'] : [] as $deptId => $dates) {
    $holidayByDept[(int) $deptId] = is_array($dates) ? $dates : [];
}
$monthNames = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
];
$monthNumber = (int) substr($month, 5, 2);
$monthLabel  = ($monthNames[$monthNumber] ?? $month) . ' ' . substr($month, 0, 4);

$queryBase = $departmentId !== null && $departmentId > 0 ? ['department' => $departmentId] : [];
$navUrl = static fn (string $targetMonth): string => site_url('schedules')
    . '?' . http_build_query($queryBase + ['month' => $targetMonth]);

/**
 * Menghasilkan HTML indikator kecil dari baris attendance_daily.
 *
 * @param array<string, mixed>|null $indicator data indikator
 *
 * @return string HTML indikator
 */
$renderIndicator = static function (?array $indicator): string {
    if ($indicator === null) {
        return '';
    }

    $status = (string) ($indicator['status'] ?? '');
    $late   = (int) ($indicator['late_minutes'] ?? 0);
    $early  = (int) ($indicator['early_leave_minutes'] ?? 0);
    $parts  = [];

    if ($status === 'EXCEPTION') {
        $parts[] = '<span class="sched-ind sched-ind-exception" title="Exception">&#9993;</span>';
    }

    if ($status === 'HADIR') {
        $parts[] = '<span class="sched-ind sched-ind-present" title="Hadir">&#10003;</span>';
    } elseif ($status === 'ALPHA') {
        $parts[] = '<span class="sched-ind sched-ind-absent" title="Alpha">A</span>';
    } elseif ($status === 'INCOMPLETE') {
        $parts[] = '<span class="sched-ind sched-ind-incomplete" title="Perlu koreksi">!</span>';
    } elseif ($status === 'PENDING') {
        $parts[] = '<span class="sched-ind sched-ind-pending" title="Pending">&#8226;</span>';
    }

    if ($late > 0) {
        $parts[] = '<span class="sched-ind sched-ind-late" title="Terlambat ' . esc((string) $late, 'attr') . ' menit">&#9650;</span>';
    }

    if ($early > 0) {
        $parts[] = '<span class="sched-ind sched-ind-early" title="Pulang cepat ' . esc((string) $early, 'attr') . ' menit">&#9660;</span>';
    }

    if ($parts === []) {
        return '';
    }

    return '<span class="sched-indicators" aria-label="Indikator kehadiran">' . implode('', $parts) . '</span>';
};
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Jadwal<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<div class="d-flex flex-wrap gap-2">
    <?php if ($canEdit): ?>
        <form action="<?= site_url('schedules/apply-defaults') ?>" method="post" class="d-inline" onsubmit="return confirm('Terapkan shift default hari ke semua sel kosong pada bulan ini? Sel yang sudah berisi tidak akan diubah.');">
            <?= csrf_field() ?>
            <input type="hidden" name="month" value="<?= esc($month, 'attr') ?>">
            <?php if ($departmentId !== null): ?>
                <input type="hidden" name="department_id" value="<?= esc((string) $departmentId, 'attr') ?>">
            <?php endif; ?>
            <button class="btn btn-outline-success btn-sm" type="submit">Terapkan Default Hari</button>
        </form>
        <button class="btn btn-outline-primary btn-sm" type="button" data-bs-toggle="collapse" data-bs-target="#massAssignCard" aria-expanded="false" aria-controls="massAssignCard">Penugasan massal</button>
        <button class="btn btn-outline-secondary btn-sm" type="button" data-bs-toggle="collapse" data-bs-target="#importScheduleCard" aria-expanded="false" aria-controls="importScheduleCard">Template &amp; Import Excel</button>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('schedules') ?>" method="get">
            <div class="col-sm-4 col-lg-3">
                <label class="form-label" for="filter-month">Bulan</label>
                <input
                    class="form-control"
                    id="filter-month"
                    name="month"
                    type="month"
                    value="<?= esc($month, 'attr') ?>"
                >
            </div>
            <div class="col-sm-5 col-lg-4">
                <label class="form-label" for="filter-department">Departemen</label>
                <select
                    class="form-select"
                    id="filter-department"
                    name="department"
                    <?= $isSupervisor ? 'disabled' : '' ?>
                >
                    <?php if (! $isSupervisor): ?>
                        <option value="">Semua departemen</option>
                    <?php endif; ?>
                    <?php foreach ($departments as $department): ?>
                        <?php
                        $id    = (int) ($department['id'] ?? 0);
                        $code  = (string) ($department['code'] ?? '');
                        $name  = (string) ($department['name'] ?? '');
                        $label = trim($code . ' - ' . $name, ' -');
                        ?>
                        <option value="<?= esc((string) $id, 'attr') ?>"<?= $departmentId === $id ? ' selected' : '' ?>>
                            <?= esc($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($isSupervisor): ?>
                    <div class="form-text">Supervisor hanya dapat melihat departemennya sendiri.</div>
                <?php endif; ?>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Tampilkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('schedules') ?>">Bulan ini</a>
            </div>
        </form>
    </div>
</div>

<?php
$importErrors = session()->getFlashdata('import_errors');
$importErrors = is_array($importErrors) ? $importErrors : [];
?>
<?php if ($canEdit && $importErrors !== []): ?>
    <div class="alert alert-warning">
        <div class="fw-semibold mb-1">Sebagian sel jadwal gagal diimpor</div>
        <div class="small mb-2">Perbaiki baris/sel berikut lalu unggah ulang. Sel kosong di file tetap tidak mengubah jadwal.</div>
        <div class="table-responsive">
            <table class="table table-sm table-bordered mb-0">
                <thead><tr><th>Baris</th><th>Pegawai</th><th>Tanggal</th><th>Pesan</th></tr></thead>
                <tbody>
                <?php foreach ($importErrors as $err): ?>
                    <tr>
                        <td><?= esc((string) ((int) ($err['line'] ?? 0))) ?></td>
                        <td><?= esc((string) ($err['employee'] ?? '-')) ?></td>
                        <td><?= esc((string) ($err['date'] ?? '-')) ?></td>
                        <td><?= esc((string) ($err['message'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php if ($canEdit): ?>
    <div class="collapse mb-3" id="importScheduleCard">
        <div class="row g-3">
            <div class="col-lg-5">
                <div class="card shadow-sm h-100">
                    <div class="card-header fw-semibold">1. Download Template Excel per Divisi</div>
                    <div class="card-body">
                        <form action="<?= site_url('schedules/template') ?>" method="get" id="templateDownloadForm">
                            <div class="mb-3">
                                <label class="form-label" for="template-month">Bulan template</label>
                                <input class="form-control" id="template-month" name="month" type="month" value="<?= esc($month, 'attr') ?>" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="template-department">Divisi / Departemen</label>
                                <select class="form-select" id="template-department" name="department_id" required>
                                    <option value="">— Pilih divisi —</option>
                                    <?php foreach ($departments as $department): ?>
                                        <?php
                                        $id    = (int) ($department['id'] ?? 0);
                                        $code  = (string) ($department['code'] ?? '');
                                        $name  = (string) ($department['name'] ?? '');
                                        $label = trim($code . ' - ' . $name, ' -');
                                        ?>
                                        <option value="<?= esc((string) $id, 'attr') ?>"<?= $departmentId === $id ? ' selected' : '' ?>>
                                            <?= esc($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button class="btn btn-outline-primary" type="submit">Download Template Excel</button>
                            <div class="form-text mt-2">
                                Berisi pegawai aktif divisi tersebut pada bulan terpilih dengan jadwal existing, serta sheet <em>Referensi Shift</em> berisi kode shift aktif dan <code>OFF</code>.
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="card shadow-sm h-100">
                    <div class="card-header fw-semibold">2. Upload &amp; Terapkan Jadwal</div>
                    <div class="card-body">
                        <form action="<?= site_url('schedules/import') ?>" method="post" enctype="multipart/form-data" id="importScheduleForm">
                            <?= csrf_field() ?>
                            <div class="row g-3">
                                <div class="col-sm-5">
                                    <label class="form-label" for="import-month">Bulan tujuan</label>
                                    <input class="form-control" id="import-month" name="month" type="month" value="<?= esc($month, 'attr') ?>" required>
                                </div>
                                <div class="col-sm-7">
                                    <label class="form-label" for="import-department">Divisi tujuan</label>
                                    <select class="form-select" id="import-department" name="department_id" required>
                                        <option value="">— Pilih divisi —</option>
                                        <?php foreach ($departments as $department): ?>
                                            <?php
                                            $id    = (int) ($department['id'] ?? 0);
                                            $code  = (string) ($department['code'] ?? '');
                                            $name  = (string) ($department['name'] ?? '');
                                            $label = trim($code . ' - ' . $name, ' -');
                                            ?>
                                            <option value="<?= esc((string) $id, 'attr') ?>"<?= $departmentId === $id ? ' selected' : '' ?>>
                                                <?= esc($label) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="schedule_file">File Excel (.xlsx, maks. 5 MB)</label>
                                    <input class="form-control" id="schedule_file" name="schedule_file" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                                    <div class="form-text">Sel kosong tidak diubah. Sel berisi kode shift mengganti (replace) jadwal lama termasuk hasil <em>Terapkan Default Hari</em>. Isi <code>OFF</code> untuk mengosongkan shift pada baris jadwal existing.</div>
                                </div>
                                <div class="col-12">
                                    <div class="form-check">
                                        <input class="form-check-input" id="import_override_holiday" name="override_holiday" type="checkbox" value="1">
                                        <label class="form-check-label" for="import_override_holiday">Izinkan shift non-OFF pada tanggal libur (<code>override_holiday</code>)</label>
                                    </div>
                                    <div class="form-text">Default tidak dicentang: shift non-OFF pada tanggal merah/libur akan ditolak per sel.</div>
                                </div>
                                <div class="col-12 d-flex flex-wrap align-items-center gap-2">
                                    <button class="btn btn-primary" type="submit">Upload &amp; Terapkan</button>
                                    <span class="small text-body-secondary">Hari yang berubah otomatis masuk antrian hitung ulang. Perubahan jadwal tidak menimpa baris terkunci/override.</span>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm mb-3">
        <div class="card-body py-2">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="fw-semibold small me-1">Kuas shift:</span>
                <button type="button" class="btn btn-sm btn-outline-secondary shift-brush active" data-shift-id="" data-shift-code="OFF" data-shift-color="" data-shift-name="OFF">OFF</button>
                <?php foreach ($shifts as $shift): ?>
                    <?php
                    $shiftId    = (int) ($shift['id'] ?? 0);
                    $shiftCode  = (string) ($shift['code'] ?? '');
                    $shiftName  = (string) ($shift['name'] ?? '');
                    $shiftColor = (string) ($shift['color'] ?? '#0d6efd');
                    $style      = 'background-color:' . esc($shiftColor, 'attr') . ';border-color:' . esc($shiftColor, 'attr') . ';color:#fff;';
                    ?>
                    <button
                        type="button"
                        class="btn btn-sm shift-brush"
                        data-shift-id="<?= esc((string) $shiftId, 'attr') ?>"
                        data-shift-code="<?= esc($shiftCode, 'attr') ?>"
                        data-shift-color="<?= esc($shiftColor, 'attr') ?>"
                        data-shift-name="<?= esc($shiftName, 'attr') ?>"
                        style="<?= $style ?>"
                        title="<?= esc($shiftName, 'attr') ?>"
                    ><?= esc($shiftCode) ?></button>
                <?php endforeach; ?>
                <span class="small text-body-secondary ms-2" id="paintStatus">Pilih kuas lalu klik sel jadwal.</span>
            </div>
            <div class="small text-body-secondary mt-1">Klik sel pegawai/tanggal untuk menerapkan kuas. Tanggal merah/libur akan meminta konfirmasi sebelum override.</div>
        </div>
    </div>

    <div class="collapse mb-3" id="massAssignCard">
        <div class="card shadow-sm">
            <div class="card-header fw-semibold">Penugasan massal</div>
            <div class="card-body">
                <form action="<?= site_url('schedules') ?>" method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="month" value="<?= esc($month, 'attr') ?>">

                    <div class="row g-3">
                        <div class="col-12 col-xl-5">
                            <label class="form-label" for="employee_ids">Pegawai</label>
                            <select class="form-select" id="employee_ids" name="employee_ids[]" multiple size="8">
                                <?php foreach ($employeeOptions as $employee): ?>
                                    <?php
                                    $id       = (int) ($employee['id'] ?? 0);
                                    $empNo    = (string) ($employee['employee_no'] ?? '');
                                    $empName  = (string) ($employee['name'] ?? '');
                                    $deptCode = (string) ($employee['department_code'] ?? '');
                                    $label    = trim($empNo . ' - ' . $empName);
                                    $label    = $deptCode !== '' ? $label . ' (' . $deptCode . ')' : $label;
                                    ?>
                                    <option value="<?= esc((string) $id, 'attr') ?>"<?= in_array($id, $selectedEmployeeIds, true) ? ' selected' : '' ?>>
                                        <?= esc($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">Kosongkan pilihan pegawai lalu pilih departemen untuk menugaskan seluruh pegawai aktif departemen tersebut.</div>
                        </div>

                        <div class="col-sm-6 col-xl-3">
                            <label class="form-label" for="assign-department">Departemen massal</label>
                            <select class="form-select" id="assign-department" name="department_id">
                                <option value="">Tidak dipakai</option>
                                <?php foreach ($departments as $department): ?>
                                    <?php
                                    $id    = (int) ($department['id'] ?? 0);
                                    $code  = (string) ($department['code'] ?? '');
                                    $name  = (string) ($department['name'] ?? '');
                                    $label = trim($code . ' - ' . $name, ' -');
                                    ?>
                                    <option value="<?= esc((string) $id, 'attr') ?>"<?= $departmentId === $id ? ' selected' : '' ?>>
                                        <?= esc($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-sm-6 col-xl-2">
                            <label class="form-label" for="date_from">Tanggal mulai</label>
                            <input
                                class="form-control"
                                id="date_from"
                                name="date_from"
                                type="date"
                                value="<?= esc($dateFrom !== '' ? $dateFrom : $monthStart, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-sm-6 col-xl-2">
                            <label class="form-label" for="date_to">Tanggal selesai</label>
                            <input
                                class="form-control"
                                id="date_to"
                                name="date_to"
                                type="date"
                                value="<?= esc($dateTo !== '' ? $dateTo : $monthStart, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-sm-6 col-xl-3">
                            <label class="form-label" for="shift_id">Shift</label>
                            <select class="form-select" id="shift_id" name="shift_id">
                                <option value="off">OFF (kosong/libur)</option>
                                <?php foreach ($shifts as $shift): ?>
                                    <?php
                                    $id    = (int) ($shift['id'] ?? 0);
                                    $code  = (string) ($shift['code'] ?? '');
                                    $name  = (string) ($shift['name'] ?? '');
                                    $start = format_time(is_string($shift['start_time'] ?? null) ? $shift['start_time'] : null);
                                    $end   = format_time(is_string($shift['end_time'] ?? null) ? $shift['end_time'] : null);
                                    ?>
                                    <option value="<?= esc((string) $id, 'attr') ?>">
                                        <?= esc($code . ' - ' . $name . ' (' . $start . '-' . $end . ')') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-sm-6 col-xl-4 d-flex align-items-end">
                            <div class="form-check mb-2">
                                <input class="form-check-input" id="override_holiday" name="override_holiday" type="checkbox" value="1">
                                <label class="form-check-label" for="override_holiday">
                                    Tetap bekerja pada tanggal merah (override_holiday)
                                </label>
                            </div>
                        </div>

                        <div class="col-12 d-flex flex-wrap gap-2">
                            <button class="btn btn-primary" type="submit">Simpan jadwal massal</button>
                            <span class="small text-body-secondary align-self-center">Maksimal 366 hari per aksi. Jadwal yang berubah otomatis masuk antrian hitung ulang.</span>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <a class="btn btn-sm btn-outline-secondary" href="<?= esc($navUrl($previousMonth), 'attr') ?>" aria-label="Bulan sebelumnya">&laquo;</a>
            <span class="fw-semibold"><?= esc($monthLabel) ?></span>
            <a class="btn btn-sm btn-outline-secondary" href="<?= esc($navUrl($nextMonth), 'attr') ?>" aria-label="Bulan berikutnya">&raquo;</a>
        </div>
        <span class="text-body-secondary small"><?= esc((string) count($employees)) ?> pegawai &middot; <?= esc((string) count($days)) ?> hari</span>
    </div>
    <div class="card-body p-0">
        <?php if ($employees === []): ?>
            <p class="text-body-secondary fst-italic mb-0 p-3">Tidak ada pegawai aktif pada filter ini.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm table-bordered align-middle mb-0 schedule-grid">
                    <thead class="table-light">
                        <tr>
                            <th scope="col" class="schedule-employee">Pegawai</th>
                            <?php foreach ($days as $day): ?>
                                <?php
                                $date       = (string) ($day['date'] ?? '');
                                $isWeekend  = (bool) ($day['is_weekend'] ?? false);
                                $isHoliday  = isset($holidayLookup[$date]);
                                $isRed      = $isWeekend || $isHoliday;
                                $headClass  = $isRed ? 'schedule-day-holiday' : ($isWeekend ? 'schedule-weekend' : '');
                                $title      = (string) ($day['weekday_label'] ?? '');
                                if ($isHoliday) {
                                    $title .= ' (libur)';
                                }
                                ?>
                                <th scope="col" class="text-center <?= esc($headClass, 'attr') ?>" title="<?= esc($title, 'attr') ?>">
                                    <div class="small fw-semibold"><?= esc((string) ($day['day'] ?? '')) ?></div>
                                    <div class="small fw-normal <?= $isRed ? 'text-danger' : 'text-body-secondary' ?>"><?= esc((string) ($day['weekday_label'] ?? '')) ?></div>
                                </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($employees as $employee): ?>
                            <?php
                            $employeeId = (int) ($employee['id'] ?? 0);
                            $employeeNo = (string) ($employee['employee_no'] ?? '');
                            $name       = (string) ($employee['name'] ?? '');
                            $deptCode   = (string) ($employee['department_code'] ?? '');
                            $empDeptId  = (int) ($employee['department_id'] ?? 0);
                            $cells      = is_array($employee['cells'] ?? null) ? $employee['cells'] : [];
                            ?>
                            <tr>
                                <th scope="row" class="schedule-employee">
                                    <div class="fw-semibold"><?= esc($name) ?></div>
                                    <div class="small text-body-secondary">
                                        <span class="font-monospace"><?= esc($employeeNo) ?></span>
                                        <?php if ($deptCode !== ''): ?>
                                            <span>&middot; <?= esc($deptCode) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </th>
                                <?php foreach ($days as $day): ?>
                                    <?php
                                    $date      = (string) ($day['date'] ?? '');
                                    $cell      = $cells[$date] ?? null;
                                    $isHoliday = isset($holidayGlobal[$date]) || in_array($date, $holidayByDept[$empDeptId] ?? [], true);
                                    $isRed     = $isHoliday || (bool) ($day['is_weekend'] ?? false);
                                    $cellClass = $isRed ? 'schedule-cell schedule-day-holiday' : 'schedule-cell';
                                    $indicator = $indicators[$employeeId][$date] ?? null;
                                    $shiftCode = is_array($cell) && $cell['shift_code'] !== null ? (string) $cell['shift_code'] : 'OFF';
                                    $shiftColor = is_array($cell) ? ($cell['shift_color'] ?? null) : null;
                                    $isOverride = is_array($cell) && (bool) ($cell['override_holiday'] ?? false);
                                    $badgeStyle = '';
                                    $badgeClass = 'text-bg-secondary';
                                    if ($shiftCode !== 'OFF' && is_string($shiftColor) && $shiftColor !== '') {
                                        $badgeStyle = ' style="background-color:' . esc($shiftColor, 'attr') . ';color:#fff;"';
                                        $badgeClass = '';
                                    } elseif ($shiftCode !== 'OFF') {
                                        $badgeClass = 'text-bg-primary';
                                    }
                                    ?>
                                    <td class="<?= esc($cellClass, 'attr') ?>">
                                        <?php if ($canEdit): ?>
                                            <button
                                                type="button"
                                                class="schedule-cell-btn"
                                                data-employee-id="<?= esc((string) $employeeId, 'attr') ?>"
                                                data-employee-name="<?= esc($name, 'attr') ?>"
                                                data-work-date="<?= esc($date, 'attr') ?>"
                                                data-department-id="<?= esc((string) $empDeptId, 'attr') ?>"
                                                data-holiday="<?= $isHoliday ? '1' : '0' ?>"
                                                data-shift-code="<?= esc($shiftCode, 'attr') ?>"
                                                data-shift-color="<?= esc(is_string($shiftColor) ? $shiftColor : '', 'attr') ?>"
                                                data-override="<?= $isOverride ? '1' : '0' ?>"
                                                aria-label="Ubah jadwal <?= esc($name, 'attr') ?> tanggal <?= esc($date, 'attr') ?>"
                                            >
                                                <span class="badge <?= esc($badgeClass, 'attr') ?> schedule-shift-badge"<?= $badgeStyle ?>><?= esc($shiftCode) ?></span><?php if ($isOverride): ?><span class="schedule-override" title="Bekerja pada hari libur">*</span><?php endif; ?>
                                                <?= $renderIndicator(is_array($indicator) ? $indicator : null) ?>
                                            </button>
                                        <?php else: ?>
                                            <div class="schedule-cell-readonly">
                                                <span class="badge <?= esc($badgeClass, 'attr') ?> schedule-shift-badge"<?= $badgeStyle ?>><?= esc($shiftCode) ?></span><?php if ($isOverride): ?><span class="schedule-override" title="Bekerja pada hari libur">*</span><?php endif; ?>
                                                <?= $renderIndicator(is_array($indicator) ? $indicator : null) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <div class="card-footer bg-white small text-body-secondary">
        <span class="me-3"><span class="schedule-override">*</span> = override hari libur</span>
        <span class="me-3"><span class="sched-ind sched-ind-present">&#10003;</span> hadir</span>
        <span class="me-3"><span class="sched-ind sched-ind-late">&#9650;</span> terlambat</span>
        <span class="me-3"><span class="sched-ind sched-ind-early">&#9660;</span> pulang cepat</span>
        <span class="me-3"><span class="sched-ind sched-ind-exception">&#9993;</span> exception</span>
        <span class="me-3"><span class="sched-ind sched-ind-incomplete">!</span> perlu koreksi</span>
        <span><span class="sched-ind sched-ind-pending">&#8226;</span> pending</span>
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<?php if ($canEdit): ?>
<script>
(() => {
    const brushes = Array.from(document.querySelectorAll('.shift-brush'));
    const statusEl = document.getElementById('paintStatus');
    const paintUrl = <?= json_encode(site_url('schedules/paint'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let csrfName = <?= json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let csrfHash = <?= json_encode(csrf_hash(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let activeBrush = { id: '', code: 'OFF', color: '', name: 'OFF' };

    const setStatus = (message, isError) => {
        if (!statusEl) return;
        statusEl.textContent = message;
        statusEl.className = 'small ms-2 ' + (isError ? 'text-danger' : 'text-body-secondary');
    };

    const selectBrush = (button) => {
        brushes.forEach((item) => item.classList.remove('active'));
        button.classList.add('active');
        activeBrush = {
            id: button.dataset.shiftId || '',
            code: button.dataset.shiftCode || 'OFF',
            color: button.dataset.shiftColor || '',
            name: button.dataset.shiftName || button.dataset.shiftCode || 'OFF'
        };
        setStatus('Kuas aktif: ' + activeBrush.code + '. Klik sel untuk menerapkan.', false);
    };

    brushes.forEach((button) => {
        button.addEventListener('click', () => selectBrush(button));
    });

    const updateCell = (button, cell) => {
        if (!cell) return;
        const code = cell.shift_code || 'OFF';
        const color = cell.shift_color || '';
        const override = !!cell.override_holiday;
        button.dataset.shiftCode = code;
        button.dataset.shiftColor = color;
        button.dataset.override = override ? '1' : '0';

        const badge = button.querySelector('.schedule-shift-badge');
        if (badge) {
            badge.textContent = code;
            badge.className = 'badge schedule-shift-badge ' + (code === 'OFF' ? 'text-bg-secondary' : '');
            badge.style.backgroundColor = (code !== 'OFF' && color) ? color : '';
            badge.style.color = (code !== 'OFF' && color) ? '#fff' : '';
            if (code !== 'OFF' && !color) {
                badge.classList.add('text-bg-primary');
            }
        }

        let star = button.querySelector('.schedule-override');
        if (override && !star) {
            star = document.createElement('span');
            star.className = 'schedule-override';
            star.title = 'Bekerja pada hari libur';
            star.textContent = '*';
            badge.insertAdjacentElement('afterend', star);
        } else if (!override && star) {
            star.remove();
        }
    };

    const paintCell = async (button, confirmedOverride) => {
        const body = new URLSearchParams();
        body.set(csrfName, csrfHash);
        body.set('employee_id', button.dataset.employeeId || '');
        body.set('work_date', button.dataset.workDate || '');
        body.set('shift_id', activeBrush.id || 'off');
        if (confirmedOverride) {
            body.set('confirmed_override', '1');
        }

        button.disabled = true;
        setStatus('Menyimpan ' + (button.dataset.employeeName || '') + ' ' + (button.dataset.workDate || '') + ' ...', false);

        try {
            const response = await fetch(paintUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: body.toString()
            });
            const data = await response.json();
            if (data.csrf_hash) {
                csrfHash = data.csrf_hash;
                document.querySelectorAll('input[name="' + csrfName + '"]').forEach((input) => {
                    input.value = csrfHash;
                });
            }

            if (data.status === 'confirm_override') {
                const ok = window.confirm(data.message || 'Tanggal ini hari libur. Tetap terapkan shift?');
                if (ok) {
                    await paintCell(button, true);
                } else {
                    setStatus('Dibatalkan. Jadwal tidak diubah.', false);
                }
                return;
            }

            if (data.status === 'saved') {
                updateCell(button, data.cell || null);
                setStatus('Tersimpan: ' + (button.dataset.employeeName || '') + ' ' + (button.dataset.workDate || '') + ' = ' + activeBrush.code + '.', false);
                return;
            }

            if (data.status === 'noop') {
                setStatus(data.message || 'Jadwal tidak berubah.', false);
                return;
            }

            setStatus(data.message || 'Gagal menyimpan jadwal.', true);
        } catch (error) {
            setStatus('Gagal menyimpan jadwal. Periksa koneksi lalu coba lagi.', true);
        } finally {
            button.disabled = false;
        }
    };

    document.querySelectorAll('.schedule-cell-btn').forEach((button) => {
        button.addEventListener('click', () => paintCell(button, false));
    });

    const importForm = document.getElementById('importScheduleForm');
    if (importForm) {
        importForm.addEventListener('submit', (event) => {
            const monthInput = document.getElementById('import-month');
            const deptSelect = document.getElementById('import-department');
            const overrideBox = document.getElementById('import_override_holiday');
            const deptLabel = deptSelect && deptSelect.selectedOptions.length > 0
                ? deptSelect.selectedOptions[0].textContent.trim()
                : '';
            const monthValue = monthInput ? monthInput.value : '';
            const overrideNote = overrideBox && overrideBox.checked
                ? 'Opsi override libur AKTIF: shift non-OFF pada tanggal libur juga akan disimpan dengan penanda override.'
                : 'Shift non-OFF pada tanggal libur akan DITOLAK (opsi override libur tidak dicentang).';

            const confirmed = window.confirm(
                'Terapkan jadwal dari Excel untuk ' + deptLabel + ' bulan ' + monthValue + '?\n\n'
                + 'Sel berisi kode shift atau OFF akan mengganti (replace) jadwal yang sudah ada; sel kosong tidak diubah.\n'
                + overrideNote + '\n\nLanjutkan upload?'
            );
            if (!confirmed) {
                event.preventDefault();
            }
        });
    }
})();
</script>
<?php endif; ?>
<?= $this->endSection() ?>
