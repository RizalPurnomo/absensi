<?php

use App\Domain\Holiday\HolidayType;

/**
 * Form tambah atau ubah hari libur.
 *
 * Nilai input dipertahankan saat validasi gagal melalui helper `old()`.
 * Lingkup kosong berarti libur berlaku untuk semua departemen.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-3 dan docs/UI_REPORTS.md A7.2.
 *
 * @var array<string, mixed>|null  $holiday     baris hari libur, atau null untuk tambah
 * @var bool                        $isEdit      true bila mengubah hari libur
 * @var list<HolidayType>           $types       pilihan jenis hari libur
 * @var list<array<string, mixed>>  $departments pilihan departemen
 */
$holiday     = $holiday ?? null;
$isEdit      = (bool) ($isEdit ?? false);
$types       = $types ?? [];
$departments = $departments ?? [];

$holidayId = $holiday === null ? 0 : (int) ($holiday['id'] ?? 0);
$action    = $isEdit
    ? site_url('holidays/' . $holidayId)
    : site_url('holidays');

$dateValue       = (string) old('holiday_date', $holiday['holiday_date'] ?? '');
$nameValue       = (string) old('name', $holiday['name'] ?? '');
$typeValue       = (string) old('type', $holiday['type'] ?? HolidayType::National->value);
$departmentValue = (string) old('department_id', $holiday['department_id'] ?? '');
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?><?= $isEdit ? 'Ubah Hari Libur' : 'Tambah Hari Libur' ?><?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('holidays') ?>">Kembali ke daftar</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <form action="<?= esc($action, 'attr') ?>" method="post" novalidate>
                    <?= csrf_field() ?>

                    <div class="row g-3">
                        <div class="col-md-5">
                            <label class="form-label" for="holiday_date">Tanggal</label>
                            <input
                                class="form-control"
                                id="holiday_date"
                                name="holiday_date"
                                type="date"
                                value="<?= esc($dateValue, 'attr') ?>"
                                required
                            >
                        </div>

                        <div class="col-md-7">
                            <label class="form-label" for="name">Nama hari libur</label>
                            <input
                                class="form-control"
                                id="name"
                                name="name"
                                type="text"
                                value="<?= esc($nameValue, 'attr') ?>"
                                maxlength="150"
                                required
                            >
                        </div>

                        <div class="col-md-5">
                            <label class="form-label" for="type">Jenis</label>
                            <select class="form-select" id="type" name="type" required>
                                <?php foreach ($types as $holidayType): ?>
                                    <option
                                        value="<?= esc($holidayType->value, 'attr') ?>"
                                        <?= $typeValue === $holidayType->value ? 'selected' : '' ?>
                                    >
                                        <?= esc($holidayType->label()) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-7">
                            <label class="form-label" for="department_id">Lingkup</label>
                            <select class="form-select" id="department_id" name="department_id">
                                <option value="">Semua departemen</option>
                                <?php foreach ($departments as $department): ?>
                                    <?php $departmentId = (int) ($department['id'] ?? 0); ?>
                                    <option
                                        value="<?= esc($departmentId, 'attr') ?>"
                                        <?= $departmentValue === (string) $departmentId ? 'selected' : '' ?>
                                    >
                                        <?= esc((string) ($department['code'] ?? '')) ?> — <?= esc((string) ($department['name'] ?? '')) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">Kosongkan untuk libur yang berlaku di semua departemen.</div>
                        </div>
                    </div>

                    <div class="alert alert-info mt-4 mb-0" role="note">
                        Menambah, mengubah, atau menghapus hari libur akan mengantrekan hitung ulang
                        pegawai aktif yang terdampak pada tanggal tersebut.
                    </div>

                    <div class="d-flex gap-2 mt-4">
                        <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Simpan perubahan' : 'Simpan' ?></button>
                        <a class="btn btn-outline-secondary" href="<?= site_url('holidays') ?>">Batal</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
