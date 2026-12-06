<?php

/**
 * Menampilkan flash message dan error validasi dari session.
 *
 * Semua pesan di-escape. Daftar tipe mengikuti flashdata yang dipakai
 * controller: success, error, warning, dan info.
 */
$flashTypes = [
    'success' => 'success',
    'error'   => 'danger',
    'warning' => 'warning',
    'info'    => 'info',
];

$flashMessages = [];

foreach ($flashTypes as $key => $alertClass) {
    $message = session()->getFlashdata($key);

    if (is_string($message) && trim($message) !== '') {
        $flashMessages[] = [
            'class'   => $alertClass,
            'message' => $message,
        ];
    }
}

$validationErrors = session()->getFlashdata('errors');

if (is_array($validationErrors)) {
    foreach ($validationErrors as $message) {
        if (is_string($message) && trim($message) !== '') {
            $flashMessages[] = [
                'class'   => 'danger',
                'message' => $message,
            ];
        }
    }
}
?>
<?php if ($flashMessages !== []): ?>
    <div aria-live="polite">
        <?php foreach ($flashMessages as $flash): ?>
            <div class="alert alert-<?= esc($flash['class'], 'attr') ?> alert-dismissible fade show" role="alert">
                <?= esc($flash['message']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
