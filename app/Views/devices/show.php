<?php

/**
 * Halaman detail satu mesin absensi.
 *
 * Menampilkan informasi mesin, status online, aksi aktivasi/nonaktivasi,
 * antrian perintah (reboot, tarik ulang log, tarik daftar pegawai), riwayat
 * perintah, serta 50 request ADMS terakhir. Semua nilai dari database di-escape
 * oleh komponen tabel; form aksi selalu menyertakan token CSRF.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.3 dan docs/ADMS_PROTOCOL.md §5.3.
 *
 * @var array<string, mixed>       $device   baris device yang sudah didekorasi service
 * @var list<array<string, mixed>> $requests log request ADMS terbaru lebih dulu
 * @var list<array<string, mixed>> $commands perintah mesin terbaru lebih dulu
 */
$device   = $device ?? [];
$requests = $requests ?? [];
$commands = $commands ?? [];

$deviceId    = (int) ($device['id'] ?? 0);
$statusValue = (string) ($device['status'] ?? '');
$isActive    = $statusValue === 'active';
$isOnline    = (bool) ($device['is_online'] ?? false);
$statusBadge = match ($statusValue) {
    'active'   => 'success',
    'pending'  => 'warning',
    'disabled' => 'secondary',
    default    => 'secondary',
};

$commandStatusBadge = static fn (string $value): string => match ($value) {
    'done'    => 'success',
    'failed'  => 'danger',
    'sent'    => 'info',
    'pending' => 'warning',
    default   => 'secondary',
};

$commandStatusLabel = static fn (string $value): string => match ($value) {
    'done'    => 'Selesai',
    'failed'  => 'Gagal',
    'sent'    => 'Terkirim',
    'pending' => 'Menunggu',
    default   => $value,
};

$requestRows = array_map(
    static fn (array $row): array => [
        format_date(is_string($row['created_at'] ?? null) ? $row['created_at'] : null, 'd-m-Y H:i:s'),
        (string) ($row['method'] ?? ''),
        (string) ($row['path'] ?? ''),
        ['text' => (string) ($row['query_string'] ?? '-'), 'class' => 'small text-break font-monospace'],
        ['text' => (string) ($row['body_excerpt'] ?? '-'), 'class' => 'small text-break font-monospace'],
    ],
    $requests,
);

$commandRows = array_map(
    static fn (array $row): array => [
        (string) ($row['id'] ?? ''),
        ['text' => (string) ($row['command_text'] ?? ''), 'class' => 'text-break font-monospace'],
        ['html' => '<span class="badge text-bg-' . $commandStatusBadge((string) ($row['status'] ?? '')) . '">'
            . esc($commandStatusLabel((string) ($row['status'] ?? ''))) . '</span>'],
        (string) ($row['return_code'] ?? '-'),
        format_date(is_string($row['created_at'] ?? null) ? $row['created_at'] : null, 'd-m-Y H:i'),
        format_date(is_string($row['sent_at'] ?? null) ? $row['sent_at'] : null, 'd-m-Y H:i'),
        format_date(is_string($row['acked_at'] ?? null) ? $row['acked_at'] : null, 'd-m-Y H:i'),
    ],
    $commands,
);

$infoRows = [
    'Serial number'          => (string) ($device['serial_number'] ?? '-'),
    'Nama'                   => (string) ($device['name'] ?? '-'),
    'Lokasi'                 => (string) ($device['location'] ?? '-'),
    'Zona waktu'             => (string) ($device['timezone'] ?? '-'),
    'Alamat IP'              => (string) ($device['ip_address'] ?? '-'),
    'Firmware'               => (string) ($device['firmware'] ?? '-'),
    'Versi push'             => (string) ($device['push_version'] ?? '-'),
    'Terakhir terlihat'      => format_date(is_string($device['last_seen_at'] ?? null) ? $device['last_seen_at'] : null, 'd-m-Y H:i:s'),
    'ATTLOG stamp terakhir'  => (string) ($device['last_attlog_stamp'] ?? '-'),
    'OPERLOG stamp terakhir' => (string) ($device['last_operlog_stamp'] ?? '-'),
    'Didaftarkan'            => format_date(is_string($device['created_at'] ?? null) ? $device['created_at'] : null, 'd-m-Y H:i'),
];
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Detail Device<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('devices') ?>">Kembali ke daftar</a>
<a class="btn btn-outline-primary btn-sm" href="<?= site_url('devices/users?device_id=' . (int) ($device['id'] ?? 0)) ?>">Pegawai mesin</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row g-3 mb-3">
    <div class="col-lg-7">
        <div class="card shadow-sm h-100">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="fw-semibold">Informasi mesin</span>
                <span class="d-flex flex-wrap gap-1">
                    <span class="badge text-bg-<?= esc($statusBadge, 'attr') ?>">
                        <?= esc((string) ($device['status_label'] ?? '-')) ?>
                    </span>
                    <span class="badge text-bg-<?= $isOnline ? 'success' : 'secondary' ?>">
                        <?= $isOnline ? 'Online' : 'Offline' ?>
                    </span>
                </span>
            </div>
            <div class="card-body">
                <dl class="row mb-0 small">
                    <?php foreach ($infoRows as $label => $value): ?>
                        <dt class="col-sm-5 col-lg-4"><?= esc($label) ?></dt>
                        <dd class="col-sm-7 col-lg-8 text-break"><?= esc($value) ?></dd>
                    <?php endforeach; ?>
                </dl>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card shadow-sm h-100">
            <div class="card-header fw-semibold">Aksi</div>
            <div class="card-body d-flex flex-column gap-3">
                <div>
                    <h2 class="h6">Status device</h2>
                    <?php if ($isActive): ?>
                        <p class="small text-body-secondary mb-2">
                            Device aktif menerima log dan memicu antrian kalkulasi.
                        </p>
                        <form action="<?= site_url('devices/' . $deviceId . '/deactivate') ?>" method="post">
                            <?= csrf_field() ?>
                            <button class="btn btn-outline-danger btn-sm" type="submit">Nonaktifkan device</button>
                        </form>
                    <?php else: ?>
                        <p class="small text-body-secondary mb-2">
                            Aktivasi akan meng-enqueue seluruh log device ini yang belum diproses.
                        </p>
                        <form action="<?= site_url('devices/' . $deviceId . '/activate') ?>" method="post">
                            <?= csrf_field() ?>
                            <button class="btn btn-success btn-sm" type="submit">Aktifkan device</button>
                        </form>
                    <?php endif; ?>
                </div>

                <hr class="my-0">

                <div>
                    <h2 class="h6">Reboot mesin</h2>
                    <p class="small text-body-secondary mb-2">
                        Perintah diambil mesin pada polling <code>getrequest</code> berikutnya.
                    </p>
                    <form action="<?= site_url('devices/' . $deviceId . '/reboot') ?>" method="post">
                        <?= csrf_field() ?>
                        <button class="btn btn-outline-primary btn-sm" type="submit"<?= $isActive ? '' : ' disabled' ?>>
                            Kirim perintah reboot
                        </button>
                    </form>
                </div>

                <hr class="my-0">

                <div>
                    <h2 class="h6">Tarik ulang log</h2>
                    <form action="<?= site_url('devices/' . $deviceId . '/pull-logs') ?>" method="post">
                        <?= csrf_field() ?>
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small mb-1" for="start-date">Dari tanggal</label>
                                <input
                                    class="form-control form-control-sm"
                                    id="start-date"
                                    name="start_date"
                                    type="date"
                                    value="<?= esc(date('Y-m-d', strtotime('-7 days')), 'attr') ?>"
                                    required
                                >
                            </div>
                            <div class="col-6">
                                <label class="form-label small mb-1" for="end-date">Sampai tanggal</label>
                                <input
                                    class="form-control form-control-sm"
                                    id="end-date"
                                    name="end_date"
                                    type="date"
                                    value="<?= esc(date('Y-m-d'), 'attr') ?>"
                                    required
                                >
                            </div>
                        </div>
                        <button class="btn btn-outline-primary btn-sm mt-2" type="submit"<?= $isActive ? '' : ' disabled' ?>>
                            Tarik ulang log
                        </button>
                    </form>
                </div>

                <hr class="my-0">

                <div>
                    <h2 class="h6">Tarik daftar pegawai</h2>
                    <p class="small text-body-secondary mb-2">
                        Meminta mesin mengirim ulang PIN dan nama penggunanya ke aplikasi.
                    </p>
                    <form action="<?= site_url('devices/' . $deviceId . '/pull-users') ?>" method="post">
                        <?= csrf_field() ?>
                        <button class="btn btn-outline-primary btn-sm" type="submit"<?= $isActive ? '' : ' disabled' ?>>
                            Tarik daftar pegawai
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card shadow-sm mb-3">
    <div class="card-header fw-semibold">Riwayat perintah (20 terakhir)</div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['ID', 'Perintah', 'Status', 'Kode', 'Dibuat', 'Dikirim', 'Diakui'],
            'rows'         => $commandRows,
            'emptyMessage' => 'Belum ada perintah untuk device ini.',
        ]) ?>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header fw-semibold">Request ADMS terakhir (50 terakhir)</div>
    <div class="card-body p-0">
        <?= view('components/table', [
            'headers'      => ['Waktu', 'Metode', 'Path', 'Query string', 'Body (ringkas)'],
            'rows'         => $requestRows,
            'emptyMessage' => 'Belum ada request yang tercatat untuk device ini.',
        ]) ?>
    </div>
</div>
<?= $this->endSection() ?>
