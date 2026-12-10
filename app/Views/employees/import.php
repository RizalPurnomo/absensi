<?php

/**
 * Halaman impor pegawai dari berkas CSV.
 *
 * Berkas diproses di memori dan tidak disimpan. Ringkasan hasil serta rincian
 * baris yang dilewati ditampilkan dari flashdata setelah pengalihan, sehingga
 * pengguna dapat memperbaiki berkas lalu mengunggahnya kembali.
 *
 * Aturan bisnis: docs/TASKS.md T-010 dan docs/UI_REPORTS.md A7.2.
 *
 * @var list<array{line: int, identifier: string, message: string}>|null $importErrors error baris impor
 */
$importErrors = session()->getFlashdata('import_errors');
$importErrors = is_array($importErrors) ? $importErrors : [];

$errorRows = array_map(
    static fn (array $error): array => [
        (string) (int) ($error['line'] ?? 0),
        (string) ($error['identifier'] ?? '-'),
        (string) ($error['message'] ?? ''),
    ],
    $importErrors,
);
?>
<?= $this->extend('layouts/app') ?>

<?= $this->section('title') ?>Impor Pegawai<?= $this->endSection() ?>

<?= $this->section('page_actions') ?>
<a class="btn btn-outline-secondary btn-sm" href="<?= site_url('employees') ?>">Kembali ke daftar</a>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="row g-3">
    <div class="col-lg-6">
        <div class="card shadow-sm h-100">
            <div class="card-body p-4">
                <h2 class="h5 mb-3">Unggah berkas CSV</h2>
                <p class="text-body-secondary">
                    Baris yang tidak valid akan dilaporkan tanpa menggagalkan baris lain.
                    Berkas dibaca di memori dan tidak disimpan di server.
                </p>

                <form action="<?= site_url('employees/import') ?>" method="post" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label class="form-label" for="csv_file">Berkas CSV</label>
                        <input
                            class="form-control"
                            id="csv_file"
                            name="csv_file"
                            type="file"
                            accept=".csv,text/csv"
                            required
                        >
                        <div class="form-text">Maksimal 2 MB, ekstensi `.csv`, pemisah koma atau titik koma.</div>
                    </div>
                    <button class="btn btn-primary" type="submit">Impor</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card shadow-sm h-100">
            <div class="card-body p-4">
                <h2 class="h5 mb-3">Format kolom</h2>
                <p class="mb-2">Urutan kolom tanpa header:</p>
                <pre class="bg-body-tertiary border rounded p-3 mb-2"><code>employee_no,pin,nik,name,department_code,position,join_date</code></pre>
                <ul class="mb-0 small text-body-secondary">
                    <li><code>employee_no</code> dan <code>pin</code> wajib dan harus unik.</li>
                    <li><code>department_code</code> harus cocok dengan kode departemen yang ada.</li>
                    <li><code>join_date</code> memakai format <code>YYYY-MM-DD</code>; boleh kosong.</li>
                    <li>Baris header opsional; bila ada, urutan kolom mengikuti nama header.</li>
                </ul>
            </div>
        </div>
    </div>
</div>

<?php if ($errorRows !== []): ?>
    <div class="card shadow-sm mt-3">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span class="fw-semibold">Baris yang dilewati</span>
            <span class="text-body-secondary small"><?= esc(count($errorRows)) ?> baris</span>
        </div>
        <div class="card-body p-0">
            <?= view('components/table', [
                'headers'      => ['Baris', 'Nomor/PIN', 'Kesalahan'],
                'rows'         => $errorRows,
                'emptyMessage' => 'Tidak ada baris yang dilewati.',
            ]) ?>
        </div>
    </div>
<?php endif; ?>
<?= $this->endSection() ?>
