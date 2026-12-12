<?php

use App\Domain\Device\DeviceStatus;

/**
 * Halaman laporan Raw Data: seluruh tap mesin pada satu tanggal.
 *
 * Tidak ada aturan bisnis pada halaman ini; nilai mentah `verify_type`
 * ditampilkan apa adanya karena artinya berbeda antar firmware. Seluruh teks
 * dari database di-escape lewat komponen tabel.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.4.
 *
 * @var list<array<string, mixed>> $items       baris tap terurut waktu menurun
 * @var int                        $total       jumlah tap yang cocok filter
 * @var string                     $date        tanggal filter `Y-m-d`
 * @var bool                       $dateInvalid true bila tanggal masukan tidak valid
 * @var int|null                   $deviceId    ID mesin terpilih, atau null
 * @var string                     $pin         PIN terpilih, atau string kosong
 * @var list<array<string, mixed>> $devices     pilihan mesin pada filter
 * @var \CodeIgniter\Pager\Pager   $pager       pager yang sudah diisi controller
 */
$items       = $items ?? [];
$total       = $total ?? 0;
$date        = $date ?? '';
$dateInvalid = $dateInvalid ?? false;
$deviceId    = $deviceId ?? null;
$pin         = $pin ?? '';
$devices     = $devices ?? [];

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

$statusBadge = static fn (string $status): string => match ($status) {
    DeviceStatus::Active->value   => 'success',
    DeviceStatus::Pending->value  => 'warning',
    DeviceStatus::Disabled->value => 'secondary',
    default                       => 'secondary',
};

$exportQuery = http_build_query(array_filter(
    [
        'date'   => $date,
        'device' => $deviceId,
        'pin'    => $pin,
    ],
    static fn (mixed $value): bool => $value !== null && $value !== '',
));
$exportUrl = site_url('reports/raw/export') . ($exportQuery === '' ? '' : '?' . $exportQuery);

$rows = array_map(
    static function (array $row) use ($statusBadge): array {
        $statusValue = (string) ($row['device_status'] ?? '');
        $statusLabel = DeviceStatus::tryFrom($statusValue)?->label() ?? $statusValue;
        $deviceName  = trim((string) ($row['device_name'] ?? ''));
        $serial      = (string) ($row['serial_number'] ?? '');
        $deviceLabel = $deviceName === '' ? $serial : $deviceName;

        $employeeCell = ($row['employee_name'] ?? null) === null
            ? ['html' => '<span class="text-body-secondary">Belum terdaftar</span>']
            : [
                'html' => esc((string) $row['employee_name']) . '<br><span class="text-body-secondary small">'
                    . esc((string) ($row['employee_no'] ?? '')) . '</span>',
            ];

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
<?php if ($dateInvalid): ?>
    <div class="alert alert-warning">Format tanggal tidak valid. Menampilkan data hari ini.</div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('reports/raw') ?>" method="get">
            <div class="col-sm-4 col-lg-3">
                <label class="form-label" for="filter-date">Tanggal <span class="text-danger">*</span></label>
                <input class="form-control" id="filter-date" name="date" type="date"
                       value="<?= esc($date, 'attr') ?>" required>
            </div>
            <div class="col-sm-4 col-lg-3">
                <label class="form-label" for="filter-device">Mesin</label>
                <select class="form-select" id="filter-device" name="device">
                    <option value="">Semua mesin</option>
                    <?= $deviceOptions === [] ? '' : implode('', $deviceOptions) ?>
                </select>
            </div>
            <div class="col-sm-4 col-lg-2">
                <label class="form-label" for="filter-pin">PIN</label>
                <input class="form-control" id="filter-pin" name="pin" type="search"
                       value="<?= esc($pin, 'attr') ?>" maxlength="20" placeholder="Semua PIN">
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('reports/raw') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Tap pada <?= esc(format_date($date)) ?></span>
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
            'emptyMessage' => 'Tidak ada tap yang cocok dengan filter pada tanggal tersebut.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
