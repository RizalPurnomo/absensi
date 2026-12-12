<?php

use App\Domain\Attendance\PeriodRange;
use App\Services\SummaryReportService;

/**
 * Halaman Summary Report: rekap payroll per pegawai dan subtotal departemen.
 *
 * Seluruh nilai dari database di-escape. Metrik sudah diagregasi repository
 * sehingga view hanya memilih format tampilan; pembatasan departemen
 * supervisor diterapkan controller dan repository.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §7 dan docs/UI_REPORTS.md §7.4.
 *
 * @var string                     $mode           mode terpilih `month` atau `period`
 * @var string                     $month          bulan terpilih `Y-m`
 * @var string                     $periodStart    tanggal awal periode `Y-m-d`
 * @var string                     $periodEnd      tanggal akhir periode `Y-m-d`
 * @var bool                       $periodInvalid  true bila bulan/periode masukan tidak valid
 * @var int|null                   $departmentId   ID departemen terpilih, atau null
 * @var string|null                $departmentName nama departemen terpilih
 * @var list<array<string, mixed>> $departments    pilihan departemen admin/HR
 * @var list<array<string, mixed>> $groups         grup metrik per departemen
 * @var bool                       $isSupervisor   true bila pengguna supervisor
 */
$mode           = $mode ?? SummaryReportService::MODE_MONTH;
$month          = $month ?? '';
$periodStart    = $periodStart ?? '';
$periodEnd      = $periodEnd ?? '';
$periodInvalid  = $periodInvalid ?? false;
$departmentId   = $departmentId ?? null;
$departmentName = $departmentName ?? null;
$departments    = $departments ?? [];
$groups         = $groups ?? [];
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

$metricCells = static function (array $metrics, string $extraClass = ''): array {
    $values = [
        (string) (int) ($metrics['scheduled_days'] ?? 0),
        (string) (int) ($metrics['present_days'] ?? 0),
        (string) (int) ($metrics['late_days'] ?? 0),
        (string) (int) ($metrics['late_minutes'] ?? 0),
        (string) (int) ($metrics['sick_days'] ?? 0),
        (string) (int) ($metrics['permission_days'] ?? 0),
        (string) (int) ($metrics['leave_days'] ?? 0),
        (string) (int) ($metrics['duty_days'] ?? 0),
        (string) (int) ($metrics['absent_days'] ?? 0),
        (string) (int) ($metrics['correction_days'] ?? 0),
        format_duration((int) ($metrics['work_minutes'] ?? 0)),
        format_duration((int) ($metrics['overtime_minutes'] ?? 0)),
    ];
    $class  = trim('text-end ' . $extraClass);

    return array_map(
        static fn (string $value): array => ['text' => $value, 'class' => $class],
        $values,
    );
};

$rows          = [];
$employeeCount = 0;

foreach ($groups as $group) {
    $groupDepartment = trim((string) ($group['departmentName'] ?? ''));
    $groupDepartment = $groupDepartment === '' ? '-' : $groupDepartment;

    foreach ($group['items'] as $item) {
        $employeeCount++;

        $rows[] = array_merge(
            [
                ['text' => (string) ($item['employeeNo'] ?? ''), 'class' => 'text-nowrap'],
                (string) ($item['employeeName'] ?? ''),
                $groupDepartment,
            ],
            $metricCells($item),
        );
    }

    $rows[] = array_merge(
        [
            ['text' => '', 'class' => 'fw-semibold table-light'],
            ['text' => 'Subtotal ' . $groupDepartment, 'class' => 'fw-semibold table-light'],
            ['text' => $groupDepartment, 'class' => 'fw-semibold table-light'],
        ],
        $metricCells($group['subtotal'] ?? [], 'fw-semibold table-light'),
    );
}

$periodLabel = format_date($periodStart) . ' s.d. ' . format_date($periodEnd);

$exportParams = ['mode' => $mode];

if ($mode === SummaryReportService::MODE_MONTH) {
    $exportParams['month'] = $month;
} else {
    $exportParams['period_start'] = $periodStart;
    $exportParams['period_end']   = $periodEnd;
}

if ($departmentId !== null) {
    $exportParams['department'] = $departmentId;
}

$exportQuery = http_build_query(array_filter(
    $exportParams,
    static fn (mixed $value): bool => $value !== null && $value !== '',
));
$exportUrl = site_url('reports/summary/export') . ($exportQuery === '' ? '' : '?' . $exportQuery);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Summary Report<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php if ($periodInvalid): ?>
    <div class="alert alert-warning">
        Bulan/periode tidak valid atau melebihi <?= esc((string) PeriodRange::MAX_DAYS) ?> hari.
        Menampilkan bulan berjalan: <strong><?= esc($periodLabel) ?></strong>.
    </div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('reports/summary') ?>" method="get">
            <div class="col-sm-4 col-lg-2">
                <label class="form-label" for="filter-month">Bulan</label>
                <input class="form-control" id="filter-month" name="month" type="month"
                       value="<?= esc($month, 'attr') ?>">
            </div>
            <div class="col-sm-4 col-lg-2">
                <label class="form-label" for="period-start">Periode mulai</label>
                <input class="form-control" id="period-start" name="period_start" type="date"
                       value="<?= esc($periodStart, 'attr') ?>">
            </div>
            <div class="col-sm-4 col-lg-2">
                <label class="form-label" for="period-end">Periode selesai</label>
                <input class="form-control" id="period-end" name="period_end" type="date"
                       value="<?= esc($periodEnd, 'attr') ?>">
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
            <div class="col-auto">
                <button class="btn btn-primary" name="mode" type="submit"
                        value="<?= esc(SummaryReportService::MODE_MONTH, 'attr') ?>">Tampilkan bulan</button>
                <button class="btn btn-outline-primary" name="mode" type="submit"
                        value="<?= esc(SummaryReportService::MODE_PERIOD, 'attr') ?>">Tampilkan rentang</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('reports/summary') ?>">Reset</a>
            </div>
        </form>
        <p class="small text-body-secondary mb-0 mt-2">
            Pilih bulan, atau isi rentang periode payroll (maksimum
            <?= esc((string) PeriodRange::MAX_DAYS) ?> hari). Periode aktif:
            <strong><?= esc($periodLabel) ?></strong>.
        </p>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Rekap payroll <?= esc($periodLabel) ?></span>
        <div class="d-flex align-items-center gap-3">
            <span class="text-body-secondary small">
                <?= esc((string) $employeeCount) ?> pegawai,
                <?= esc((string) count($groups)) ?> departemen
            </span>
            <a class="btn btn-sm btn-outline-success" href="<?= esc($exportUrl) ?>">Export CSV</a>
        </div>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => [
                'No. Pegawai',
                'Nama',
                'Departemen',
                'Hari Kerja Terjadwal',
                'Hadir',
                'Terlambat (hari)',
                'Total Menit Terlambat',
                'Sakit',
                'Izin',
                'Cuti',
                'Dinas Luar',
                'Alpha',
                'Perlu Koreksi',
                'Total Jam Kerja',
                'Total Lembur (jam)',
            ],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada baris kehadiran yang cocok dengan filter pada periode tersebut.',
            'caption'      => 'Total Jam Kerja dan Total Lembur ditampilkan dalam format jam:menit.',
        ]) ?>
    </div>
</div>
<?= $this->endSection() ?>
