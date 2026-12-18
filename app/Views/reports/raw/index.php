<?php

use App\Domain\Attendance\PeriodRange;
use App\Domain\Device\DeviceStatus;

/**
 * Halaman laporan Raw Data: seluruh tap mesin pada satu rentang tanggal.
 *
 * Tidak ada aturan bisnis pada halaman ini; nilai mentah `verify_type`
 * ditampilkan apa adanya karena artinya berbeda antar firmware. Seluruh teks
 * dari database di-escape lewat komponen tabel.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.4.
 *
 * @var list<array<string, mixed>>                       $items         baris tap terurut waktu menurun
 * @var int                                              $total         jumlah tap yang cocok filter
 * @var string                                           $periodStart   tanggal awal filter `Y-m-d`
 * @var string                                           $periodEnd     tanggal akhir filter `Y-m-d`
 * @var bool                                             $periodInvalid true bila rentang tanggal masukan tidak valid
 * @var int|null                                         $deviceId      ID mesin terpilih, atau null
 * @var list<string>                                     $pins          daftar PIN terpilih
 * @var list<array<string, mixed>>                       $devices       pilihan mesin pada filter
 * @var list<array{pin: string, name: string|null}>      $deviceUsers   pilihan pegawai tarikan mesin
 * @var \CodeIgniter\Pager\Pager                         $pager         pager yang sudah diisi controller
 */
$items         = $items ?? [];
$total         = $total ?? 0;
$periodStart   = $periodStart ?? '';
$periodEnd     = $periodEnd ?? '';
$periodInvalid = $periodInvalid ?? false;
$deviceId      = $deviceId ?? null;
$pins          = $pins ?? [];
$devices       = $devices ?? [];
$deviceUsers   = $deviceUsers ?? [];

$deviceOptions = array_map(
    static function (array $device) use ($deviceId): string {
        $id     = (int) ($device['id'] ?? 0);
        $name   = trim((string) ($device['name'] ?? ''));
        $serial = (string) ($device['serial_number'] ?? '');
        $label  = $name === '' ? $serial : $name . ' (' . $serial . ')';

        return '<option value="' . esc((string) $id, 'attr') . '"'
            . ($deviceId === $id ? ' selected' : '') . '>'
            . esc($label) . '</option>';
    },
    $devices,
);

$employeeOptions = array_map(
    static function (array $user): array {
        $pin  = (string) ($user['pin'] ?? '');
        $name = trim((string) ($user['name'] ?? ''));

        return [
            'value' => $pin,
            'label' => $name === '' ? $pin : $pin . ' - ' . $name,
        ];
    },
    $deviceUsers,
);

$statusBadge = static fn (string $status): string => match ($status) {
    DeviceStatus::Active->value   => 'success',
    DeviceStatus::Pending->value  => 'warning',
    DeviceStatus::Disabled->value => 'secondary',
    default                       => 'secondary',
};

$exportQuery = http_build_query(array_filter(
    [
        'period_start' => $periodStart,
        'period_end'   => $periodEnd,
        'device'       => $deviceId,
        'pins'         => $pins === [] ? null : $pins,
    ],
    static fn (mixed $value): bool => $value !== null && $value !== '',
));
$exportUrl = site_url('reports/raw/export') . ($exportQuery === '' ? '' : '?' . $exportQuery);

$periodTitle = $periodStart === $periodEnd
    ? 'Tap pada ' . format_date($periodStart)
    : 'Tap periode ' . format_date($periodStart) . ' s.d. ' . format_date($periodEnd);

$rows = array_map(
    static function (array $row) use ($statusBadge): array {
        $statusValue    = (string) ($row['device_status'] ?? '');
        $statusLabel    = DeviceStatus::tryFrom($statusValue)?->label() ?? $statusValue;
        $deviceName     = trim((string) ($row['device_name'] ?? ''));
        $serial         = (string) ($row['serial_number'] ?? '');
        $deviceLabel    = $deviceName === '' ? $serial : $deviceName;
        $deviceUserName = trim((string) ($row['device_user_name'] ?? ''));

        $employeeCell = ($row['employee_name'] ?? null) !== null
            ? [
                'html' => esc((string) $row['employee_name']) . '<br><span class="text-body-secondary small">'
                    . esc((string) ($row['employee_no'] ?? '')) . '</span>',
            ]
            : ($deviceUserName !== ''
                ? [
                    'html' => esc($deviceUserName) . '<br><span class="text-body-secondary small">Dari mesin</span>',
                ]
                : ['html' => '<span class="text-body-secondary">Belum terdaftar</span>']);

        return [
            ['text' => format_date(is_string($row['punch_time'] ?? null) ? $row['punch_time'] : null, 'd-m-Y H:i:s'), 'class' => 'text-nowrap'],
            [
                'html' => esc($deviceLabel) . '<br><span class="text-body-secondary small">'
                    . esc($serial) . '</span>',
            ],
            (string) ($row['pin'] ?? ''),
            $employeeCell,
            ['html' => '<span class="badge text-bg-' . $statusBadge($statusValue) . '">'
                . esc($statusLabel) . '</span>'],
            $row['verify_type'] === null ? '-' : (string) (int) $row['verify_type'],
            ['text' => format_date(is_string($row['received_at'] ?? null) ? $row['received_at'] : null, 'd-m-Y H:i:s'), 'class' => 'text-nowrap'],
        ];
    },
    $items,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Raw Data<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php if ($periodInvalid): ?>
    <div class="alert alert-warning">
        Rentang tanggal tidak valid atau melebihi <?= esc((string) PeriodRange::MAX_DAYS) ?> hari.
        Menampilkan data hari ini.
    </div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('reports/raw') ?>" method="get">
            <div class="col-sm-6 col-lg-2">
                <label class="form-label" for="period-start">Periode mulai <span class="text-danger">*</span></label>
                <input class="form-control" id="period-start" name="period_start" type="date"
                       value="<?= esc($periodStart, 'attr') ?>" required>
            </div>
            <div class="col-sm-6 col-lg-2">
                <label class="form-label" for="period-end">Periode selesai <span class="text-danger">*</span></label>
                <input class="form-control" id="period-end" name="period_end" type="date"
                       value="<?= esc($periodEnd, 'attr') ?>" required>
            </div>
            <div class="col-sm-6 col-lg-2">
                <label class="form-label" for="filter-device">Mesin</label>
                <select class="form-select" id="filter-device" name="device">
                    <option value="">Semua mesin</option>
                    <?= $deviceOptions === [] ? '' : implode('', $deviceOptions) ?>
                </select>
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="filter-raw-employee">Pegawai</label>
                <?= view('components/multi_select_dropdown', [
                    'id'                => 'filter-raw-employee',
                    'name'              => 'pins[]',
                    'placeholder'       => 'Semua pegawai',
                    'searchPlaceholder' => 'Ketik nama atau PIN...',
                    'emptyMessage'      => 'Belum ada data pegawai dari mesin.',
                    'options'           => $employeeOptions,
                    'selectedValues'    => $pins,
                ]) ?>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('reports/raw') ?>">Reset</a>
            </div>
        </form>
        <p class="small text-body-secondary mb-0 mt-2">
            Rentang periode maksimum <?= esc((string) PeriodRange::MAX_DAYS) ?> hari.
        </p>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold"><?= esc($periodTitle) ?></span>
        <div class="d-flex align-items-center gap-3">
            <span class="text-body-secondary small"><?= esc((string) $total) ?> baris ditemukan</span>
            <a class="btn btn-sm btn-outline-success" href="<?= esc($exportUrl) ?>">Export CSV</a>
        </div>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => [
                'Waktu Tap',
                'Mesin',
                'PIN',
                'Nama Pegawai',
                'Status Mesin',
                'Verify',
                'Diterima Pada',
            ],
            'rows'         => $rows,
            'emptyMessage' => 'Tidak ada tap yang cocok dengan filter pada periode tersebut.',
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
