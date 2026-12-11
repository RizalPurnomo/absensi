<?php

use App\Domain\Schedule\PatternCycle;

/**
 * Form tambah atau ubah pola jadwal mingguan/rotasi.
 *
 * Nilai input dipertahankan saat validasi gagal melalui helper `old()`.
 * Seluruh baris hari (0-30) dirender agar tetap berfungsi tanpa JavaScript;
 * skrip kecil menyembunyikan baris di luar panjang siklus dan mengganti label
 * Senin/Minggu menjadi nomor hari rotasi.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-2 dan docs/UI_REPORTS.md bagian 7.2/7.3.
 *
 * @var array<string, mixed>|null  $pattern    baris pola beserta `days`, atau null untuk tambah
 * @var bool                        $isEdit     true bila mengubah pola
 * @var list<array<string, mixed>>  $employees  pilihan pegawai aktif
 * @var list<array<string, mixed>>  $shifts     pilihan shift
 * @var int                         $maxCycle   batas atas panjang siklus
 * @var int                         $weeklyDays panjang siklus mingguan
 */
$pattern    = $pattern ?? null;
$isEdit     = (bool) ($isEdit ?? false);
$employees  = $employees ?? [];
$shifts     = $shifts ?? [];
$maxCycle   = (int) ($maxCycle ?? PatternCycle::MAX_CYCLE_DAYS);
$weeklyDays = (int) ($weeklyDays ?? PatternCycle::WEEKLY_DAYS);

$patternId = $pattern === null ? 0 : (int) ($pattern['id'] ?? 0);
$action    = $isEdit
    ? site_url('schedules/patterns/' . $patternId)
    : site_url('schedules/patterns');

$employeeValue = (string) old('employee_id', $pattern['employee_id'] ?? '');
$fromValue     = (string) old('effective_from', $pattern['effective_from'] ?? '');
$toValue       = (string) old('effective_to', $pattern['effective_to'] ?? '');
$cycleValue    = (string) old('cycle_days', $pattern['cycle_days'] ?? (string) $weeklyDays);
$cycleNumber   = (int) $cycleValue;
$cycleNumber   = $cycleNumber >= PatternCycle::MIN_CYCLE_DAYS && $cycleNumber <= $maxCycle
    ? $cycleNumber
    : $weeklyDays;

$oldDays    = old('days');
$oldDays    = is_array($oldDays) ? $oldDays : [];
$savedDays  = is_array($pattern['days'] ?? null) ? $pattern['days'] : [];
$dayValues  = [];

for ($index = 0; $index < $maxCycle; $index++) {
    if (array_key_exists($index, $oldDays)) {
        $dayValues[$index] = (string) $oldDays[$index];

        continue;
    }

    $saved = $savedDays[$index] ?? null;
    $dayValues[$index] = $saved === null ? 'off' : (string) $saved;
}

$weeklyLabels = array_values(PatternCycle::labels($weeklyDays));
$rotationLabels = array_values(PatternCycle::labels($maxCycle));

$shiftLabels = array_map(
    static function (array $shift): array {
        $code  = (string) ($shift['code'] ?? '');
        $name  = (string) ($shift['name'] ?? '');
        $start = format_time(is_string($shift['start_time'] ?? null) ? $shift['start_time'] : null);
        $end   = format_time(is_string($shift['end_time'] ?? null) ? $shift['end_time'] : null);
        $label = $code . ' - ' . $name . ' (' . $start . '-' . $end . ')';

        if ((int) ($shift['is_active'] ?? 0) !== 1) {
            $label .= ' [nonaktif]';
        }

        return [
            'id'    => (int) ($shift['id'] ?? 0),
            'label' => $label,
        ];
    },
    $shifts,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?><?= $isEdit ? 'Ubah Pola Jadwal' : 'Tambah Pola Jadwal' ?><?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('schedules/patterns') ?>">Kembali ke daftar</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-lg-9">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <form action="<?= esc($action, 'attr') ?>" method="post" novalidate>
                    <?= csrf_field() ?>

                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label" for="employee_id">Pegawai</label>
                            <select class="form-select" id="employee_id" name="employee_id" required>
                                <option value="">Pilih pegawai aktif</option>
                                <?php foreach ($employees as $employee): ?>
                                    <?php $optionId = (string) (int) ($employee['id'] ?? 0); ?>
                                    <option value="<?= esc($optionId, 'attr') ?>"<?= $employeeValue === $optionId ? ' selected' : '' ?>>
                                        <?= esc((string) ($employee['employee_no'] ?? '')) ?> -
                                        <?= esc((string) ($employee['name'] ?? '')) ?>
                                        (<?= esc((string) ($employee['department_code'] ?? '')) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-sm-6 col-lg-4">
                            <label class="form-label" for="effective_from">Mulai berlaku</label>
                            <input
                                class="form-control"
                                id="effective_from"
                                name="effective_from"
                                type="date"
                                value="<?= esc($fromValue, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-sm-6 col-lg-4">
                            <label class="form-label" for="effective_to">Selesai berlaku</label>
                            <input
                                class="form-control"
                                id="effective_to"
                                name="effective_to"
                                type="date"
                                value="<?= esc($toValue, 'attr') ?>"
                            >
                            <div class="form-text">Kosongkan bila pola berlaku tanpa batas.</div>
                        </div>

                        <div class="col-sm-6 col-lg-4">
                            <label class="form-label" for="cycle_days">Panjang siklus (hari)</label>
                            <input
                                class="form-control"
                                id="cycle_days"
                                name="cycle_days"
                                type="number"
                                min="<?= esc(PatternCycle::MIN_CYCLE_DAYS, 'attr') ?>"
                                max="<?= esc($maxCycle, 'attr') ?>"
                                step="1"
                                value="<?= esc($cycleValue, 'attr') ?>"
                                required
                            >
                            <div class="form-text">7 = pola mingguan, selain itu rotasi N hari.</div>
                        </div>

                        <div class="col-12">
                            <div class="alert alert-light border mb-0" id="cycle-hint"></div>
                        </div>

                        <div class="col-12">
                            <h2 class="h6 mt-2">Komposisi hari</h2>
                            <p class="text-body-secondary small mb-2">
                                Pilih shift untuk setiap urutan hari, atau OFF bila hari tersebut libur.
                            </p>

                            <?php for ($index = 0; $index < $maxCycle; $index++): ?>
                                <div class="row g-2 align-items-center mb-2 day-row<?= $index < $cycleNumber ? '' : ' d-none' ?>" data-index="<?= esc($index, 'attr') ?>">
                                    <label class="col-sm-3 col-form-label day-label" for="day-<?= esc($index, 'attr') ?>">
                                        <?= esc($cycleNumber === $weeklyDays ? ($weeklyLabels[$index] ?? '') : $rotationLabels[$index]) ?>
                                    </label>
                                    <div class="col-sm-9">
                                        <select class="form-select" id="day-<?= esc($index, 'attr') ?>" name="days[<?= esc($index, 'attr') ?>]">
                                            <option value="off"<?= $dayValues[$index] === 'off' ? ' selected' : '' ?>>OFF (tanpa shift)</option>
                                            <?php foreach ($shiftLabels as $shift): ?>
                                                <option value="<?= esc($shift['id'], 'attr') ?>"<?= $dayValues[$index] === (string) $shift['id'] ? ' selected' : '' ?>>
                                                    <?= esc($shift['label']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                            <?php endfor; ?>
                        </div>

                        <div class="col-12 d-flex flex-wrap gap-2">
                            <button class="btn btn-primary" type="submit">Simpan pola</button>
                            <a class="btn btn-outline-secondary" href="<?= site_url('schedules/patterns') ?>">Batal</a>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script type="module">
const cycleInput = document.getElementById('cycle_days');
const hint = document.getElementById('cycle-hint');
const rows = Array.from(document.querySelectorAll('.day-row'));
const weeklyLabels = <?= json_encode($weeklyLabels, JSON_THROW_ON_ERROR) ?>;
const rotationLabels = <?= json_encode($rotationLabels, JSON_THROW_ON_ERROR) ?>;

/**
 * Menampilkan baris hari sesuai panjang siklus dan memperbarui labelnya.
 */
const refreshDays = () => {
    const parsed = Number.parseInt(cycleInput.value, 10);
    const cycle = Number.isFinite(parsed) ? Math.min(Math.max(parsed, <?= (int) PatternCycle::MIN_CYCLE_DAYS ?>), <?= (int) $maxCycle ?>) : <?= (int) $weeklyDays ?>;
    const weekly = cycle === <?= (int) $weeklyDays ?>;

    rows.forEach((row) => {
        const index = Number.parseInt(row.dataset.index, 10);
        row.classList.toggle('d-none', index >= cycle);

        const label = row.querySelector('.day-label');
        label.textContent = weekly ? (weeklyLabels[index] ?? '') : (rotationLabels[index] ?? '');
    });

    hint.textContent = weekly
        ? 'Pola mingguan: indeks 0 = Senin. Tanggal mulai wajib hari Senin.'
        : `Pola rotasi ${cycle} hari: urutan hari dimulai dari tanggal mulai.`;
};

cycleInput.addEventListener('input', refreshDays);
refreshDays();
</script>
<?= $this->endSection() ?>
