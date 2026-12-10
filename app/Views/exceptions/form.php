<?php

/**
 * Form tambah atau ubah pengajuan exception pegawai.
 *
 * Nilai input dipertahankan saat validasi gagal melalui helper `old()`. Jam
 * parsial boleh dikosongkan untuk pengajuan seharian; bila diisi, tanggal
 * mulai dan selesai wajib sama.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5 dan docs/UI_REPORTS.md bagian 7.2.
 *
 * @var array<string, mixed>|null  $exception baris pengajuan, atau null untuk tambah
 * @var bool                       $isEdit    true bila mengubah pengajuan
 * @var list<array<string, mixed>> $employees pilihan pegawai aktif
 * @var list<array<string, mixed>> $types     pilihan jenis exception aktif
 */
$exception = $exception ?? null;
$isEdit    = (bool) ($isEdit ?? false);
$employees = $employees ?? [];
$types     = $types ?? [];

$exceptionId = $exception === null ? 0 : (int) ($exception['id'] ?? 0);
$action      = $isEdit
    ? site_url('exceptions/' . $exceptionId)
    : site_url('exceptions');

$dateValue = static function (string $field) use ($exception): string {
    $value = $exception[$field] ?? null;

    return is_string($value) && $value !== '' ? substr($value, 0, 10) : '';
};

$timeValue = static function (string $field) use ($exception): string {
    $value = $exception[$field] ?? null;

    if (! is_string($value) || $value === '') {
        return '';
    }

    $formatted = format_time($value);

    return $formatted === '-' ? '' : $formatted;
};

$employeeValue = (string) old('employee_id', $exception['employee_id'] ?? '');
$typeValue     = (string) old('exception_type_id', $exception['exception_type_id'] ?? '');
$startDate     = (string) old('start_date', $dateValue('start_date'));
$endDate       = (string) old('end_date', $dateValue('end_date'));
$startTime     = (string) old('start_time', $timeValue('start_time'));
$endTime       = (string) old('end_time', $timeValue('end_time'));
$reasonValue   = (string) old('reason', $exception['reason'] ?? '');

$employeeOptions = array_map(
    static function (array $employee) use ($employeeValue): string {
        $id    = (string) (int) ($employee['id'] ?? 0);
        $label = (string) ($employee['employee_no'] ?? '') . ' — ' . (string) ($employee['name'] ?? '');
        $department = (string) ($employee['department_name'] ?? '');

        if ($department !== '') {
            $label .= ' (' . $department . ')';
        }

        return '<option value="' . esc($id, 'attr') . '"' . ($employeeValue === $id ? ' selected' : '') . '>'
            . esc($label) . '</option>';
    },
    $employees,
);

$typeOptions = array_map(
    static function (array $type) use ($typeValue): string {
        $id    = (string) (int) ($type['id'] ?? 0);
        $label = (string) ($type['code'] ?? '') . ' — ' . (string) ($type['name'] ?? '');

        return '<option value="' . esc($id, 'attr') . '"' . ($typeValue === $id ? ' selected' : '') . '>'
            . esc($label) . '</option>';
    },
    $types,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?><?= $isEdit ? 'Ubah Pengajuan Exception' : 'Ajukan Exception' ?><?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('exceptions') ?>">Kembali ke daftar</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <form action="<?= esc($action, 'attr') ?>" method="post" novalidate>
                    <?= csrf_field() ?>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="employee_id">Pegawai</label>
                            <select class="form-select" id="employee_id" name="employee_id" required>
                                <option value="">Pilih pegawai</option>
                                <?= $employeeOptions === [] ? '' : implode('', $employeeOptions) ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="exception_type_id">Jenis exception</label>
                            <select class="form-select" id="exception_type_id" name="exception_type_id" required>
                                <option value="">Pilih jenis</option>
                                <?= $typeOptions === [] ? '' : implode('', $typeOptions) ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="start_date">Tanggal mulai</label>
                            <input
                                class="form-control"
                                id="start_date"
                                name="start_date"
                                type="date"
                                value="<?= esc($startDate, 'attr') ?>"
                                required
                            >
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="end_date">Tanggal selesai</label>
                            <input
                                class="form-control"
                                id="end_date"
                                name="end_date"
                                type="date"
                                value="<?= esc($endDate, 'attr') ?>"
                                required
                            >
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="start_time">Jam mulai (opsional)</label>
                            <input
                                class="form-control"
                                id="start_time"
                                name="start_time"
                                type="time"
                                value="<?= esc($startTime, 'attr') ?>"
                            >
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="end_time">Jam selesai (opsional)</label>
                            <input
                                class="form-control"
                                id="end_time"
                                name="end_time"
                                type="time"
                                value="<?= esc($endTime, 'attr') ?>"
                            >
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="reason">Alasan</label>
                            <textarea
                                class="form-control"
                                id="reason"
                                name="reason"
                                rows="3"
                                maxlength="255"
                            ><?= esc($reasonValue) ?></textarea>
                        </div>
                        <div class="col-12">
                            <div class="alert alert-info mb-0" role="alert">
                                Kosongkan kedua jam untuk pengajuan seharian. Bila jam diisi, pengajuan
                                berlaku parsial dan hanya untuk satu hari (tanggal mulai sama dengan selesai).
                                Pengajuan baru berstatus menunggu sampai disetujui.
                            </div>
                        </div>
                    </div>

                    <div class="d-flex gap-2 mt-4">
                        <button class="btn btn-primary" type="submit">
                            <?= $isEdit ? 'Simpan perubahan' : 'Ajukan exception' ?>
                        </button>
                        <a class="btn btn-outline-secondary" href="<?= site_url('exceptions') ?>">Batal</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
