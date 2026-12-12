<?php

use App\Domain\Attendance\AttendanceStatus;
use App\Services\CalculateService;

/**
 * Halaman Calculate untuk hitung ulang, koreksi manual, dan kunci periode.
 *
 * Seluruh nilai dari database di-escape. Form override dan kunci memakai
 * CSRF; tombol buka kunci hanya dirender untuk admin walaupun service tetap
 * memeriksa role.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.3 dan docs/BUSINESS_RULES.md §5/§7.
 *
 * @var string                     $periodStart      tanggal awal periode `Y-m-d`
 * @var string                     $periodEnd        tanggal akhir periode `Y-m-d`
 * @var int|null                   $departmentId     ID departemen terpilih, atau null
 * @var list<array<string, mixed>> $corrections      baris INCOMPLETE/PENDING
 * @var int                        $totalCorrections jumlah seluruh baris koreksi
 * @var list<array<string, mixed>> $withoutSchedule  pegawai aktif tanpa jadwal
 * @var int                        $queueCount       sisa antrian kalkulasi
 * @var list<array<string, mixed>> $runs             riwayat `calculation_runs`
 * @var list<array<string, mixed>> $periods          periode payroll terakhir
 * @var list<array<string, mixed>> $departments      pilihan departemen
 * @var array<string, mixed>|null  $currentPeriod    periode terpilih bila sudah pernah dikunci
 * @var int                        $pendingCount     jumlah baris INCOMPLETE/PENDING
 * @var \CodeIgniter\Pager\Pager   $pager            pager daftar koreksi
 * @var bool                       $isAdmin          true bila pengguna admin
 * @var list<AttendanceStatus>     $statuses         pilihan status override
 */
$periodStart      = $periodStart ?? '';
$periodEnd        = $periodEnd ?? '';
$departmentId     = $departmentId ?? null;
$corrections      = $corrections ?? [];
$totalCorrections = $totalCorrections ?? 0;
$withoutSchedule  = $withoutSchedule ?? [];
$queueCount       = $queueCount ?? 0;
$runs             = $runs ?? [];
$periods          = $periods ?? [];
$departments      = $departments ?? [];
$currentPeriod    = $currentPeriod ?? null;
$pendingCount     = $pendingCount ?? 0;
$isAdmin          = $isAdmin ?? false;
$statuses         = $statuses ?? [];

$isLocked      = $currentPeriod !== null && $currentPeriod['locked_at'] !== null;
$departmentOpts = array_map(
    static function (array $department) use ($departmentId): string {
        $id = (int) ($department['id'] ?? 0);

        return '<option value="' . esc((string) $id, 'attr') . '"'
            . ($departmentId === $id ? ' selected' : '') . '>'
            . esc((string) ($department['code'] ?? '') . ' — ' . (string) ($department['name'] ?? ''))
            . '</option>';
    },
    $departments,
);

$statusOptions = array_map(
    static fn (AttendanceStatus $status): string => '<option value="' . esc($status->value, 'attr') . '">'
        . esc($status->label()) . '</option>',
    $statuses,
);

$periodLabel = format_date($periodStart) . ' s.d. ' . format_date($periodEnd);

$correctionRows = array_map(
    static function (array $row): array {
        $statusValue = (string) ($row['status'] ?? '');

        return [
            'id'           => (int) ($row['id'] ?? 0),
            'employeeId'   => (int) ($row['employee_id'] ?? 0),
            'workDate'     => (string) ($row['work_date'] ?? ''),
            'employeeNo'   => (string) ($row['employee_no'] ?? ''),
            'employeeName' => (string) ($row['employee_name'] ?? ''),
            'department'   => (string) ($row['department_name'] ?? '-'),
            'shift'        => (string) ($row['shift_code'] ?? '-'),
            'statusValue'  => $statusValue,
            'statusLabel'  => AttendanceStatus::tryFrom($statusValue)?->label() ?? $statusValue,
            'badgeClass'   => $statusValue === AttendanceStatus::Incomplete->value ? 'warning' : 'secondary',
            'firstIn'      => is_string($row['first_in'] ?? null) ? $row['first_in'] : null,
            'lastOut'      => is_string($row['last_out'] ?? null) ? $row['last_out'] : null,
            'lateMinutes'  => (int) ($row['late_minutes'] ?? 0),
        ];
    },
    $corrections,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Calculate<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('calculate') ?>" method="get">
            <div class="col-sm-4 col-lg-3">
                <label class="form-label" for="period-start">Periode mulai</label>
                <input class="form-control" id="period-start" name="period_start" type="date"
                       value="<?= esc($periodStart, 'attr') ?>" required>
            </div>
            <div class="col-sm-4 col-lg-3">
                <label class="form-label" for="period-end">Periode selesai</label>
                <input class="form-control" id="period-end" name="period_end" type="date"
                       value="<?= esc($periodEnd, 'attr') ?>" required>
            </div>
            <div class="col-sm-4 col-lg-3">
                <label class="form-label" for="department">Departemen</label>
                <select class="form-select" id="department" name="department">
                    <option value="">Semua departemen</option>
                    <?= $departmentOpts === [] ? '' : implode('', $departmentOpts) ?>
                </select>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
            </div>
        </form>
        <p class="small text-body-secondary mb-0 mt-2">
            Periode maksimum <?= esc((string) \App\Domain\Attendance\PeriodRange::MAX_DAYS) ?> hari.
            Periode aktif: <strong><?= esc($periodLabel) ?></strong>.
        </p>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="text-body-secondary small">Sisa antrian kalkulasi</div>
                <div class="fs-4 fw-semibold"><?= esc((string) $queueCount) ?></div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="text-body-secondary small">Baris perlu koreksi</div>
                <div class="fs-4 fw-semibold"><?= esc((string) $totalCorrections) ?></div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="text-body-secondary small">Pegawai tanpa jadwal</div>
                <div class="fs-4 fw-semibold"><?= esc((string) count($withoutSchedule)) ?></div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="text-body-secondary small">Status periode</div>
                <div class="fs-4 fw-semibold">
                    <?= $isLocked ? '<span class="badge text-bg-danger">Terkunci</span>' : '<span class="badge text-bg-success">Terbuka</span>' ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="card shadow-sm h-100">
            <div class="card-header fw-semibold">Hitung ulang manual</div>
            <div class="card-body">
                <p class="small text-body-secondary">
                    Mengantrikan seluruh pegawai aktif pada periode dan departemen terpilih.
                    Baris terkunci atau hasil override manual tidak ditimpa worker.
                </p>
                <form action="<?= site_url('calculate/enqueue') ?>" method="post" class="d-flex flex-wrap gap-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="period_start" value="<?= esc($periodStart, 'attr') ?>">
                    <input type="hidden" name="period_end" value="<?= esc($periodEnd, 'attr') ?>">
                    <input type="hidden" name="department_id" value="<?= esc((string) ($departmentId ?? ''), 'attr') ?>">
                    <button class="btn btn-primary" type="submit">Hitung Ulang</button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card shadow-sm h-100">
            <div class="card-header fw-semibold">Kunci periode</div>
            <div class="card-body">
                <?php if ($isLocked): ?>
                    <p class="small text-body-secondary mb-0">
                        Periode ini sudah terkunci sejak <?= esc(format_date((string) $currentPeriod['locked_at'])) ?>
                        oleh <?= esc((string) ($currentPeriod['locked_by_name'] ?? $currentPeriod['locked_by'] ?? '-')) ?>.
                    </p>
                <?php else: ?>
                    <?php if ($pendingCount > 0): ?>
                        <div class="alert alert-warning py-2 small">
                            Masih ada <?= esc((string) $pendingCount) ?> baris INCOMPLETE/PENDING.
                            <?= $isAdmin ? 'Admin dapat memaksa kunci dengan catatan tertulis.' : 'Selesaikan koreksi terlebih dahulu.' ?>
                        </div>
                    <?php endif; ?>
                    <form action="<?= site_url('calculate/lock') ?>" method="post" class="row g-2">
                        <?= csrf_field() ?>
                        <input type="hidden" name="period_start" value="<?= esc($periodStart, 'attr') ?>">
                        <input type="hidden" name="period_end" value="<?= esc($periodEnd, 'attr') ?>">
                        <div class="col-12">
                            <label class="form-label small mb-1" for="lock-note">Catatan kunci (wajib bila memaksa)</label>
                            <input class="form-control form-control-sm" id="lock-note" name="lock_note" type="text"
                                   maxlength="<?= esc((string) CalculateService::MAX_NOTE_LENGTH, 'attr') ?>">
                        </div>
                        <?php if ($isAdmin): ?>
                            <div class="col-12 form-check ms-2">
                                <input class="form-check-input" id="force-lock" name="force" type="checkbox" value="1">
                                <label class="form-check-label small" for="force-lock">Paksa kunci walau masih ada koreksi</label>
                            </div>
                        <?php endif; ?>
                        <div class="col-12">
                            <button class="btn btn-danger" type="submit">Kunci periode</button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if ($withoutSchedule !== []): ?>
    <div class="card shadow-sm mb-3 border-warning">
        <div class="card-header fw-semibold text-warning-emphasis">
            Peringatan: pegawai aktif tanpa jadwal pada periode ini
        </div>
        <div class="card-body">
            <p class="small text-body-secondary">
                Pegawai berikut tidak memiliki satu pun baris jadwal pada periode terpilih sehingga
                berisiko terbaca OFF pada laporan. Lengkapi jadwal sebelum mengunci periode.
            </p>
            <ul class="mb-0 small">
                <?php foreach ($withoutSchedule as $employee): ?>
                    <li>
                        <?= esc((string) ($employee['employee_no'] ?? '')) ?> —
                        <?= esc((string) ($employee['name'] ?? '')) ?>
                        (<?= esc((string) ($employee['department_name'] ?? '-')) ?>)
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Baris yang perlu koreksi</span>
        <span class="text-body-secondary small"><?= esc((string) $totalCorrections) ?> baris</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-striped align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th scope="col">Aksi</th>
                        <th scope="col">Tanggal</th>
                        <th scope="col">Pegawai</th>
                        <th scope="col">Departemen</th>
                        <th scope="col">Shift</th>
                        <th scope="col">Status</th>
                        <th scope="col">Masuk</th>
                        <th scope="col">Pulang</th>
                        <th scope="col">Terlambat (mnt)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($correctionRows === []): ?>
                        <tr>
                            <td class="text-center text-body-secondary py-4" colspan="9">
                                Tidak ada baris INCOMPLETE/PENDING pada periode ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($correctionRows as $row): ?>
                            <tr>
                                <td>
                                    <button class="btn btn-sm btn-outline-secondary" type="button"
                                            data-bs-toggle="collapse"
                                            data-bs-target="#override-<?= esc((string) $row['id'], 'attr') ?>"
                                            aria-expanded="false"
                                            aria-controls="override-<?= esc((string) $row['id'], 'attr') ?>">
                                        Koreksi
                                    </button>
                                </td>
                                <td class="text-nowrap"><?= esc(format_date($row['workDate'])) ?></td>
                                <td>
                                    <?= esc($row['employeeNo']) ?><br>
                                    <span class="text-body-secondary small"><?= esc($row['employeeName']) ?></span>
                                </td>
                                <td><?= esc($row['department']) ?></td>
                                <td><?= esc($row['shift']) ?></td>
                                <td>
                                    <span class="badge text-bg-<?= esc($row['badgeClass'], 'attr') ?>">
                                        <?= esc($row['statusLabel']) ?>
                                    </span>
                                </td>
                                <td class="text-nowrap"><?= esc(format_time($row['firstIn'])) ?></td>
                                <td class="text-nowrap"><?= esc(format_time($row['lastOut'])) ?></td>
                                <td><?= esc((string) $row['lateMinutes']) ?></td>
                            </tr>
                            <tr class="collapse" id="override-<?= esc((string) $row['id'], 'attr') ?>">
                                <td colspan="9" class="bg-body-tertiary">
                                    <form class="row g-2" action="<?= site_url('calculate/override') ?>" method="post">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="period_start" value="<?= esc($periodStart, 'attr') ?>">
                                        <input type="hidden" name="period_end" value="<?= esc($periodEnd, 'attr') ?>">
                                        <input type="hidden" name="department_id" value="<?= esc((string) ($departmentId ?? ''), 'attr') ?>">
                                        <input type="hidden" name="employee_id" value="<?= esc((string) $row['employeeId'], 'attr') ?>">
                                        <input type="hidden" name="work_date" value="<?= esc($row['workDate'], 'attr') ?>">
                                        <div class="col-sm-3">
                                            <label class="form-label small mb-1">Status</label>
                                            <select class="form-select form-select-sm" name="status">
                                                <option value="">Tidak diubah</option>
                                                <?= $statusOptions === [] ? '' : implode('', $statusOptions) ?>
                                            </select>
                                        </div>
                                        <div class="col-6 col-sm-2">
                                            <label class="form-label small mb-1">Terlambat (mnt)</label>
                                            <input class="form-control form-control-sm" type="number" min="0" step="1" name="late_minutes">
                                        </div>
                                        <div class="col-6 col-sm-2">
                                            <label class="form-label small mb-1">Pulang cepat (mnt)</label>
                                            <input class="form-control form-control-sm" type="number" min="0" step="1" name="early_leave_minutes">
                                        </div>
                                        <div class="col-6 col-sm-2">
                                            <label class="form-label small mb-1">Kerja (mnt)</label>
                                            <input class="form-control form-control-sm" type="number" min="0" step="1" name="work_minutes">
                                        </div>
                                        <div class="col-6 col-sm-2">
                                            <label class="form-label small mb-1">Lembur (mnt)</label>
                                            <input class="form-control form-control-sm" type="number" min="0" step="1" name="overtime_minutes">
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label small mb-1">Catatan manual (wajib)</label>
                                            <input class="form-control form-control-sm" type="text" name="manual_note"
                                                   maxlength="<?= esc((string) CalculateService::MAX_NOTE_LENGTH, 'attr') ?>" required>
                                        </div>
                                        <div class="col-12">
                                            <button class="btn btn-sm btn-primary" type="submit">Simpan override</button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>

<div class="card shadow-sm mb-3">
    <div class="card-header fw-semibold">Hasil eksekusi kalkulasi terakhir</div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['Mulai', 'Selesai', 'Periode', 'Pemicu', 'Status', 'Diproses', 'Ditulis', 'Dilewati'],
            'rows'         => array_map(
                static fn (array $run): array => [
                    ['text' => format_date(is_string($run['started_at'] ?? null) ? $run['started_at'] : null, 'd-m-Y H:i:s')],
                    ['text' => format_date(is_string($run['finished_at'] ?? null) ? $run['finished_at'] : null, 'd-m-Y H:i:s')],
                    format_date(is_string($run['period_start'] ?? null) ? $run['period_start'] : null)
                        . ' s.d. '
                        . format_date(is_string($run['period_end'] ?? null) ? $run['period_end'] : null),
                    (string) ($run['triggered_by'] ?? '-'),
                    (string) ($run['status'] ?? '-'),
                    (string) (int) ($run['stats']['processed'] ?? 0),
                    (string) (int) ($run['stats']['written'] ?? 0),
                    (string) (int) ($run['stats']['skipped'] ?? 0),
                ],
                $runs,
            ),
            'emptyMessage' => 'Belum ada eksekusi kalkulasi.',
        ]) ?>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header fw-semibold">Periode payroll terakhir</div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers' => ['Periode', 'Status', 'Dikunci pada', 'Oleh', 'Aksi'],
            'rows'    => array_map(
                static function (array $period) use ($isAdmin): array {
                    $id     = (int) ($period['id'] ?? 0);
                    $locked = ($period['locked_at'] ?? null) !== null;
                    $action = $locked && $isAdmin
                        ? '<form action="' . esc(site_url('calculate/unlock/' . $id), 'attr') . '" method="post" '
                            . 'onsubmit="return confirm(\'Buka kunci periode ini?\')">'
                            . csrf_field()
                            . '<button class="btn btn-sm btn-outline-danger" type="submit">Buka kunci</button></form>'
                        : '-';

                    return [
                        format_date(is_string($period['period_start'] ?? null) ? $period['period_start'] : null)
                            . ' s.d. '
                            . format_date(is_string($period['period_end'] ?? null) ? $period['period_end'] : null),
                        ['html' => $locked
                            ? '<span class="badge text-bg-danger">Terkunci</span>'
                            : '<span class="badge text-bg-success">Terbuka</span>'],
                        format_date(is_string($period['locked_at'] ?? null) ? $period['locked_at'] : null, 'd-m-Y H:i:s'),
                        (string) ($period['locked_by_name'] ?? $period['locked_by'] ?? '-'),
                        ['html' => $action],
                    ];
                },
                $periods,
            ),
            'emptyMessage' => 'Belum ada periode payroll yang dikunci.',
        ]) ?>
    </div>
</div>
<?= $this->endSection() ?>
