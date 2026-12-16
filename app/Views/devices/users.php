<?php

use App\Domain\Device\DeviceUserPushStatus;

/**
 * Halaman daftar pengguna yang dilaporkan mesin absensi (Pegawai Mesin).
 *
 * Menampilkan PIN dan nama panggilan dari `device_users` beserta status
 * pemetaannya ke pegawai. Baris yang belum terhubung dapat dipetakan ke
 * pegawai yang ada atau dibuatkan pegawai baru. Seluruh data dari database
 * di-escape; HTML form aksi dibuat di sini karena tepercaya.
 *
 * Aturan bisnis: docs/TASKS.md T-033/T-034 dan docs/UI_REPORTS.md §7.3.
 *
 * @var list<array<string, mixed>> $items     baris pengguna mesin dari service
 * @var int                        $total     jumlah baris yang cocok filter
 * @var string                     $search    kata kunci aktif
 * @var int                        $deviceId  ID mesin filter, atau 0 untuk semua
 * @var string                     $mapping   status pemetaan filter, atau string kosong
 * @var list<array<string, mixed>> $devices   mesin untuk pilihan filter
 * @var list<array<string, mixed>> $employees pegawai untuk pilihan pemetaan
 * @var bool                       $hasDepartments true bila ada departemen untuk pegawai baru
 * @var \CodeIgniter\Pager\Pager   $pager     pager yang sudah diisi controller
 */
$items     = $items ?? [];
$total     = $total ?? 0;
$search    = $search ?? '';
$deviceId  = (int) ($deviceId ?? 0);
$mapping   = $mapping ?? '';
$devices   = $devices ?? [];
$employees = $employees ?? [];
$hasDepartments = (bool) ($hasDepartments ?? false);

$hasEmployees = $employees !== [];

$mappingOptions = [
    ''         => 'Semua status',
    'unmapped' => 'Belum terhubung',
    'mapped'   => 'Sudah terhubung',
];

$deviceOptions = array_map(
    static function (array $device) use ($deviceId): string {
        $id    = (int) ($device['id'] ?? 0);
        $label = (string) ($device['name'] ?? '') . ' (' . (string) ($device['serial_number'] ?? '') . ')';

        return '<option value="' . $id . '"' . ($deviceId === $id ? ' selected' : '') . '>'
            . esc($label) . '</option>';
    },
    $devices,
);
$deviceOptionsHtml = implode('', $deviceOptions);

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

/**
 * Membuat tautan ke halaman ubah pegawai yang sudah terhubung.
 *
 * @param int $employeeId ID pegawai tujuan
 *
 * @return string HTML tepercaya
 */
$employeeLink = static fn (int $employeeId): string => '<a class="btn btn-sm btn-outline-secondary" href="'
    . esc(site_url('employees/' . $employeeId . '/edit'), 'attr') . '">Lihat pegawai</a>';

/**
 * Membuat form pengiriman nama untuk satu baris yang sudah terhubung.
 *
 * @param int    $userId ID baris `device_users`
 * @param string $pin    PIN mesin untuk label aksesibilitas
 *
 * @return string HTML tepercaya
 */
$pushNameForm = static function (int $userId, string $pin): string {
    return '<form class="d-inline" action="'
        . esc(site_url('devices/users/' . $userId . '/push-name'), 'attr') . '" method="post">'
        . csrf_field()
        . '<button class="btn btn-sm btn-outline-primary" type="submit" '
        . 'aria-label="Kirim nama untuk PIN ' . esc($pin, 'attr') . '">Kirim nama</button>'
        . '</form>';
};

/**
 * Menyusun aksi untuk baris pengguna mesin yang belum terhubung.
 *
 * Form "Hubungkan" hanya dirender bila ada pegawai, sedangkan tombol
 * "Buat pegawai" membutuhkan minimal satu departemen.
 *
 * @param int    $userId              ID baris `device_users`
 * @param string $pin                 PIN mesin untuk label aksesibilitas
 * @param string $employeeOptionsHtml pilihan pegawai yang sudah di-escape
 * @param bool   $hasEmployees        true bila ada pegawai yang dapat dipilih
 * @param bool   $hasDepartments      true bila ada departemen untuk pegawai baru
 *
 * @return array{text?:string, html?:string, class?:string} sel aksi
 */
$unmappedAction = static function (
    int $userId,
    string $pin,
    string $employeeOptionsHtml,
    bool $hasEmployees,
    bool $hasDepartments,
): array {
    $parts = [];

    if ($hasEmployees) {
        $parts[] = '<form class="d-flex flex-wrap gap-2" action="'
            . esc(site_url('devices/users/' . $userId . '/link'), 'attr') . '" method="post">'
            . csrf_field()
            . '<select class="form-select form-select-sm w-auto" name="employee_id" required '
            . 'aria-label="Pegawai untuk PIN ' . esc($pin, 'attr') . '">'
            . '<option value="">Pilih pegawai</option>' . $employeeOptionsHtml . '</select>'
            . '<button class="btn btn-sm btn-primary" type="submit">Hubungkan</button>'
            . '</form>';
    }

    if ($hasDepartments) {
        $parts[] = '<a class="btn btn-sm btn-outline-primary" href="'
            . esc(site_url('devices/users/' . $userId . '/create-employee'), 'attr') . '">Buat pegawai</a>';
    }

    if ($parts === []) {
        return ['text' => 'Lengkapi data pegawai/departemen.'];
    }

    return ['html' => '<div class="d-flex flex-wrap gap-2">' . implode('', $parts) . '</div>'];
};

$rows = array_map(
    static function (array $user) use (
        $employeeOptionsHtml,
        $hasEmployees,
        $hasDepartments,
        $employeeLink,
        $pushNameForm,
        $unmappedAction,
    ): array {
        $userId      = (int) ($user['id'] ?? 0);
        $pin         = (string) ($user['pin'] ?? '');
        $employeeId  = $user['employee_id'] === null ? null : (int) $user['employee_id'];
        $isMapped    = $employeeId !== null;
        $deviceLabel = trim((string) ($user['device_name'] ?? ''));
        $serial      = (string) ($user['serial_number'] ?? '');

        if ($serial !== '') {
            $deviceLabel = $deviceLabel === '' ? $serial : $deviceLabel . ' (' . $serial . ')';
        }

        $employeeCell = $isMapped
            ? ['html' => '<span class="fw-semibold">' . esc((string) ($user['employee_name'] ?? '-')) . '</span>'
                . '<br><span class="text-body-secondary small">' . esc((string) ($user['employee_no'] ?? '')) . '</span>']
            : '-';

        $action = $isMapped
            ? ['html' => $employeeLink($employeeId) . ' ' . $pushNameForm($userId, $pin)]
            : $unmappedAction($userId, $pin, $employeeOptionsHtml, $hasEmployees, $hasDepartments);

        $pushStatus = DeviceUserPushStatus::tryFrom((string) ($user['push_status'] ?? ''));

        return [
            $deviceLabel,
            ['text' => $pin, 'class' => 'font-monospace fw-semibold'],
            (string) ($user['name'] ?? '-'),
            ['html' => $isMapped
                ? '<span class="badge text-bg-success">Terhubung</span>'
                : '<span class="badge text-bg-warning">Belum</span>'],
            $employeeCell,
            $pushStatus?->label() ?? '-',
            format_date(is_string($user['last_seen_at'] ?? null) ? $user['last_seen_at'] : null, 'd-m-Y H:i'),
            $action,
        ];
    },
    $items,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Pegawai Mesin<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('devices') ?>">Kembali ke device</a>
<a class="btn btn-outline-primary btn-sm" href="<?= site_url('devices/unmapped-pins') ?>">PIN belum terdaftar</a>
<form class="d-inline" action="<?= site_url('devices/users/push-all') ?>" method="post">
    <?= csrf_field() ?>
    <button class="btn btn-outline-primary btn-sm" type="submit">Kirim semua nama</button>
</form>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php if (! $hasEmployees): ?>
    <div class="alert alert-warning" role="alert">
        Belum ada pegawai terdaftar. Baris mesin dapat dibuatkan pegawai baru melalui tombol Buat pegawai
        pada baris yang belum terhubung.
    </div>
<?php endif; ?>
<?php if (! $hasDepartments): ?>
    <div class="alert alert-warning" role="alert">
        Belum ada departemen. Tambahkan departemen terlebih dahulu agar pegawai baru dapat dibuat dari baris mesin.
    </div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
    <div class="card-body">
        <form class="row gy-2 gx-3 align-items-end" action="<?= site_url('devices/users') ?>" method="get">
            <div class="col-sm-6 col-lg-4">
                <label class="form-label" for="filter-q">Cari PIN, nama mesin, atau pegawai</label>
                <input
                    class="form-control"
                    id="filter-q"
                    name="q"
                    type="search"
                    value="<?= esc($search, 'attr') ?>"
                    maxlength="150"
                >
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="filter-device">Mesin</label>
                <select class="form-select" id="filter-device" name="device_id">
                    <option value="0">Semua mesin</option>
                    <?= $deviceOptionsHtml ?>
                </select>
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="filter-status">Status pemetaan</label>
                <select class="form-select" id="filter-status" name="status">
                    <?php foreach ($mappingOptions as $value => $label): ?>
                        <option value="<?= esc($value, 'attr') ?>"<?= $mapping === $value ? ' selected' : '' ?>>
                            <?= esc($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-outline-secondary" href="<?= site_url('devices/users') ?>">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold">Pengguna mesin</span>
        <span class="text-body-secondary small"><?= esc($total) ?> baris ditemukan</span>
    </div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['Mesin', 'PIN', 'Nama di mesin', 'Status', 'Pegawai', 'Sinkron', 'Terakhir terlihat', 'Aksi'],
            'rows'         => $rows,
            'emptyMessage' => 'Belum ada pengguna mesin yang cocok dengan filter.',
        ]) ?>
    </div>
    <?php if ($pager->getPageCount() > 1): ?>
        <div class="card-footer bg-white">
            <?= $pager->links('default', 'bootstrap_full') ?>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
