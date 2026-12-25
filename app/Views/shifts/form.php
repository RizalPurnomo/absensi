<?php

/**
 * Form tambah atau ubah shift kerja.
 *
 * Nilai input dipertahankan saat validasi gagal melalui helper `old()`. Jam
 * dari database berformat `H:i:s` dinormalisasi menjadi `H:i` agar cocok
 * dengan input bertipe `time`. Checkbox memakai input tersembunyi bernilai 0
 * sehingga status tidak terkirim dianggap nonaktif/tidak lintas hari. Warna
 * memakai color picker dan hari default memakai tujuh checkbox Senin–Minggu.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-4, docs/UI_REPORTS.md bagian 7.2, dan T-038.
 *
 * @var array<string, mixed>|null $shift  baris shift, atau null untuk tambah
 * @var bool                       $isEdit true bila mengubah shift
 */
$shift  = $shift ?? null;
$isEdit = (bool) ($isEdit ?? false);

$shiftId = $shift === null ? 0 : (int) ($shift['id'] ?? 0);
$action  = $isEdit
    ? site_url('shifts/' . $shiftId)
    : site_url('shifts');

$timeValue = static function (string $field, string $fallback = '') use ($shift): string {
    $value = $shift[$field] ?? null;

    if (! is_string($value) || $value === '') {
        return $fallback;
    }

    $formatted = format_time($value);

    return $formatted === '-' ? $fallback : $formatted;
};

$numberValue = static function (string $field, int $fallback) use ($shift): string {
    $value = $shift[$field] ?? null;

    return $value === null ? (string) $fallback : (string) (int) $value;
};

$rawDays       = old('default_days', $shift['default_days'] ?? '');
$selectedDays  = is_array($rawDays)
    ? array_map('strval', $rawDays)
    : ($rawDays === '' || $rawDays === null ? [] : str_split((string) $rawDays));
$dayLabels     = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];

$codeValue         = (string) old('code', $shift['code'] ?? '');
$nameValue         = (string) old('name', $shift['name'] ?? '');
$colorValue        = (string) old('color', $shift['color'] ?? '#0d6efd');
$startValue        = (string) old('start_time', $timeValue('start_time'));
$endValue          = (string) old('end_time', $timeValue('end_time'));
$overnightValue    = (string) old('is_overnight', (string) (int) ($shift['is_overnight'] ?? 0));
$breakStartValue   = (string) old('break_start', $timeValue('break_start'));
$breakDuration     = (string) old('break_duration_min', $numberValue('break_duration_min', 0));
$checkinOpenValue  = (string) old('checkin_open_before_min', $numberValue('checkin_open_before_min', 180));
$checkoutCloseValue = (string) old('checkout_close_after_min', $numberValue('checkout_close_after_min', 360));
$lateTolerance     = (string) old('late_tolerance_min', $numberValue('late_tolerance_min', 0));
$earlyTolerance    = (string) old('early_leave_tolerance_min', $numberValue('early_leave_tolerance_min', 0));
$minWorkValue      = (string) old('min_work_min', $numberValue('min_work_min', 0));
$overtimeMinValue  = (string) old('overtime_min_min', $numberValue('overtime_min_min', 30));
$overtimeStepValue = (string) old('overtime_step_min', $numberValue('overtime_step_min', 30));
$activeValue       = (string) old('is_active', $shift === null ? '1' : (string) (int) ($shift['is_active'] ?? 0));
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?><?= $isEdit ? 'Ubah Shift' : 'Tambah Shift' ?><?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('shifts') ?>">Kembali ke daftar</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-xl-10">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <form action="<?= esc($action, 'attr') ?>" method="post" novalidate>
                    <?= csrf_field() ?>

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label" for="code">Kode</label>
                            <input
                                class="form-control font-monospace"
                                id="code"
                                name="code"
                                type="text"
                                value="<?= esc($codeValue, 'attr') ?>"
                                maxlength="20"
                                required
                                autocomplete="off"
                            >
                            <div class="form-text">Maksimal 20 karakter: huruf, angka, titik, garis bawah, atau tanda hubung.</div>
                        </div>

                        <div class="col-md-8">
                            <label class="form-label" for="name">Nama</label>
                            <input
                                class="form-control"
                                id="name"
                                name="name"
                                type="text"
                                value="<?= esc($nameValue, 'attr') ?>"
                                maxlength="100"
                                required
                            >
                        </div>

                        <div class="col-sm-4">
                            <label class="form-label" for="color">Warna</label>
                            <input
                                class="form-control form-control-color w-100"
                                id="color"
                                name="color"
                                type="color"
                                value="<?= esc($colorValue, 'attr') ?>"
                                maxlength="7"
                            >
                            <div class="form-text">Penanda warna shift pada grid jadwal.</div>
                        </div>

                        <div class="col-12">
                            <span class="form-label d-block">Hari default</span>
                            <div class="d-flex flex-wrap gap-3">
                                <?php foreach ($dayLabels as $dayNumber => $dayLabel): ?>
                                    <div class="form-check">
                                        <input
                                            class="form-check-input"
                                            id="default_day_<?= $dayNumber ?>"
                                            name="default_days[]"
                                            type="checkbox"
                                            value="<?= $dayNumber ?>"
                                            <?= in_array((string) $dayNumber, $selectedDays, true) ? 'checked' : '' ?>
                                        >
                                        <label class="form-check-label" for="default_day_<?= $dayNumber ?>"><?= esc($dayLabel) ?></label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="form-text">Satu hari hanya boleh menjadi default satu shift aktif; tombol Terapkan Default Hari hanya mengisi sel yang masih kosong.</div>
                        </div>

                        <div class="col-sm-4">
                            <label class="form-label" for="start_time">Jam masuk</label>
                            <input
                                class="form-control"
                                id="start_time"
                                name="start_time"
                                type="time"
                                value="<?= esc($startValue, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-sm-4">
                            <label class="form-label" for="end_time">Jam pulang</label>
                            <input
                                class="form-control"
                                id="end_time"
                                name="end_time"
                                type="time"
                                value="<?= esc($endValue, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-sm-4 d-flex align-items-end pb-2">
                            <div class="form-check">
                                <input type="hidden" name="is_overnight" value="0">
                                <input
                                    class="form-check-input"
                                    id="is_overnight"
                                    name="is_overnight"
                                    type="checkbox"
                                    value="1"
                                    <?= $overnightValue === '1' ? 'checked' : '' ?>
                                >
                                <label class="form-check-label" for="is_overnight">Lintas hari</label>
                                <div class="form-text">Jam pulang jatuh pada hari berikutnya.</div>
                            </div>
                        </div>

                        <div class="col-sm-4">
                            <label class="form-label" for="break_start">Mulai istirahat</label>
                            <input
                                class="form-control"
                                id="break_start"
                                name="break_start"
                                type="time"
                                value="<?= esc($breakStartValue, 'attr') ?>"
                            >
                            <div class="form-text">Kosongkan bila shift tidak memiliki istirahat.</div>
                        </div>

                        <div class="col-sm-4">
                            <label class="form-label" for="break_duration_min">Durasi istirahat (menit)</label>
                            <input
                                class="form-control"
                                id="break_duration_min"
                                name="break_duration_min"
                                type="number"
                                min="0"
                                max="65535"
                                step="1"
                                value="<?= esc($breakDuration, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-sm-4">
                            <label class="form-label" for="min_work_min">Jam kerja minimum (menit)</label>
                            <input
                                class="form-control"
                                id="min_work_min"
                                name="min_work_min"
                                type="number"
                                min="0"
                                max="65535"
                                step="1"
                                value="<?= esc($minWorkValue, 'attr') ?>"
                                required
                            >
                            <div class="form-text">0 berarti tidak ada batas minimum.</div>
                        </div>

                        <div class="col-sm-6">
                            <label class="form-label" for="checkin_open_before_min">Jendela tap masuk sebelum shift (menit)</label>
                            <input
                                class="form-control"
                                id="checkin_open_before_min"
                                name="checkin_open_before_min"
                                type="number"
                                min="0"
                                max="65535"
                                step="1"
                                value="<?= esc($checkinOpenValue, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-sm-6">
                            <label class="form-label" for="checkout_close_after_min">Jendela tap pulang setelah shift (menit)</label>
                            <input
                                class="form-control"
                                id="checkout_close_after_min"
                                name="checkout_close_after_min"
                                type="number"
                                min="0"
                                max="65535"
                                step="1"
                                value="<?= esc($checkoutCloseValue, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-sm-6">
                            <label class="form-label" for="late_tolerance_min">Toleransi terlambat (menit)</label>
                            <input
                                class="form-control"
                                id="late_tolerance_min"
                                name="late_tolerance_min"
                                type="number"
                                min="0"
                                max="65535"
                                step="1"
                                value="<?= esc($lateTolerance, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-sm-6">
                            <label class="form-label" for="early_leave_tolerance_min">Toleransi pulang cepat (menit)</label>
                            <input
                                class="form-control"
                                id="early_leave_tolerance_min"
                                name="early_leave_tolerance_min"
                                type="number"
                                min="0"
                                max="65535"
                                step="1"
                                value="<?= esc($earlyTolerance, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-sm-6">
                            <label class="form-label" for="overtime_min_min">Lembur minimum (menit)</label>
                            <input
                                class="form-control"
                                id="overtime_min_min"
                                name="overtime_min_min"
                                type="number"
                                min="0"
                                max="65535"
                                step="1"
                                value="<?= esc($overtimeMinValue, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-sm-6">
                            <label class="form-label" for="overtime_step_min">Kelipatan lembur (menit)</label>
                            <input
                                class="form-control"
                                id="overtime_step_min"
                                name="overtime_step_min"
                                type="number"
                                min="0"
                                max="65535"
                                step="1"
                                value="<?= esc($overtimeStepValue, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-12">
                            <div class="form-check">
                                <input type="hidden" name="is_active" value="0">
                                <input
                                    class="form-check-input"
                                    id="is_active"
                                    name="is_active"
                                    type="checkbox"
                                    value="1"
                                    <?= $activeValue === '1' ? 'checked' : '' ?>
                                >
                                <label class="form-check-label" for="is_active">Shift aktif</label>
                            </div>
                        </div>
                    </div>

                    <div class="alert alert-info mt-4 mb-0" role="note">
                        Mengubah atau menonaktifkan shift akan mengantrekan hitung ulang jadwal masa kini
                        dan mendatang yang memakai shift ini, kecuali periode yang sudah dikunci.
                    </div>

                    <div class="d-flex gap-2 mt-4">
                        <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Simpan perubahan' : 'Simpan' ?></button>
                        <a class="btn btn-outline-secondary" href="<?= site_url('shifts') ?>">Batal</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
