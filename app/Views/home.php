<?php

/**
 * Halaman dashboard setelah pengguna berhasil login.
 *
 * Menampilkan kartu ringkas device, PIN belum terdaftar, antrian kalkulasi,
 * dan kehadiran hari ini. Seluruh angka berasal dari `DashboardService` dan
 * sudah dibatasi departemen untuk supervisor; view hanya mengatur tampilan.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.1, 7.2, dan 7.3.
 *
 * @var array<string, mixed>|null                    $user             pengguna yang sedang login
 * @var \App\Domain\Dashboard\DashboardSummary       $summary          ringkasan angka dashboard
 * @var bool                                         $canViewDevices   true bila role boleh membuka data device
 * @var bool                                         $canViewCalculate true bila role boleh membuka Calculate
 */
$user              = $user ?? [];
$canViewDevices    = $canViewDevices ?? false;
$canViewCalculate  = $canViewCalculate ?? false;
$displayName       = (string) ($user['name'] ?? $user['username'] ?? '');
$dateLabel         = format_date($summary->date->format('Y-m-d'), 'd-m-Y');

$deviceCards = [
    [
        'label' => 'Device Online',
        'value' => $summary->devicesOnline,
        'tone'  => 'success',
        'hint'  => 'Terhubung dalam 5 menit terakhir',
        'link'  => $canViewDevices ? site_url('devices') : null,
    ],
    [
        'label' => 'Device Offline',
        'value' => $summary->devicesOffline,
        'tone'  => 'secondary',
        'hint'  => 'Tidak ada kabar lebih dari 5 menit',
        'link'  => $canViewDevices ? site_url('devices') : null,
    ],
    [
        'label' => 'PIN Belum Terdaftar',
        'value' => $summary->unmappedPins,
        'tone'  => $summary->unmappedPins > 0 ? 'warning' : 'secondary',
        'hint'  => 'PIN mesin yang belum dipetakan ke pegawai',
        'link'  => $canViewDevices ? site_url('devices/unmapped-pins') : null,
    ],
    [
        'label' => 'Antrian Kalkulasi',
        'value' => $summary->queuePending,
        'tone'  => $summary->queuePending > 0 ? 'info' : 'secondary',
        'hint'  => 'Pasangan pegawai-tanggal menunggu diproses',
        'link'  => $canViewCalculate ? site_url('calculate') : null,
    ],
];

$attendanceCards = [
    ['label' => 'Hadir', 'value' => $summary->presentToday, 'tone' => 'success'],
    ['label' => 'Terlambat', 'value' => $summary->lateToday, 'tone' => 'warning'],
    ['label' => 'Alpha', 'value' => $summary->absentToday, 'tone' => 'danger'],
    ['label' => 'Pending', 'value' => $summary->pendingToday, 'tone' => 'info'],
];
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Dashboard<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="card shadow-sm mb-4">
    <div class="card-body p-4">
        <h2 class="h5 mb-1">Selamat datang, <?= esc($displayName) ?></h2>
        <p class="text-body-secondary mb-0">
            Ringkasan operasional dan kehadiran tanggal <?= esc($dateLabel) ?>.
        </p>
    </div>
</div>

<section class="mb-4" aria-labelledby="dashboard-operational-title">
    <h2 class="h6 text-uppercase text-body-secondary mb-3" id="dashboard-operational-title">
        Ringkasan Operasional
    </h2>
    <div class="row g-3">
        <?php foreach ($deviceCards as $card): ?>
            <div class="col-sm-6 col-xl-3">
                <div class="card shadow-sm h-100 border-0 border-start border-4 border-<?= esc($card['tone'], 'attr') ?>">
                    <div class="card-body">
                        <p class="text-uppercase text-body-secondary small fw-semibold mb-1">
                            <?= esc($card['label']) ?>
                        </p>
                        <p class="display-6 fw-semibold mb-1"
                           aria-label="<?= esc($card['label'] . ': ' . $card['value'], 'attr') ?>">
                            <?= esc((string) $card['value']) ?>
                        </p>
                        <p class="small text-body-secondary mb-2"><?= esc($card['hint']) ?></p>
                        <?php if ($card['link'] !== null): ?>
                            <a class="small" href="<?= esc($card['link'], 'attr') ?>">Lihat detail</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<section aria-labelledby="dashboard-attendance-title">
    <h2 class="h6 text-uppercase text-body-secondary mb-3" id="dashboard-attendance-title">
        Kehadiran Hari Ini
    </h2>
    <div class="row g-3">
        <?php foreach ($attendanceCards as $card): ?>
            <div class="col-sm-6 col-xl-3">
                <div class="card shadow-sm h-100 border-0 border-start border-4 border-<?= esc($card['tone'], 'attr') ?>">
                    <div class="card-body">
                        <p class="text-uppercase text-body-secondary small fw-semibold mb-1">
                            <?= esc($card['label']) ?>
                        </p>
                        <p class="display-6 fw-semibold mb-0"
                           aria-label="<?= esc($card['label'] . ': ' . $card['value'], 'attr') ?>">
                            <?= esc((string) $card['value']) ?>
                        </p>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</section>
<?= $this->endSection() ?>
