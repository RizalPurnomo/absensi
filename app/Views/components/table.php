<?php

/**
 * Komponen tabel responsif Bootstrap 5.
 *
 * Sel skalar selalu di-escape. Untuk tombol atau tautan aksi, pemanggil dapat
 * mengirim sel berupa array dengan kunci `html` yang berisi HTML tepercaya
 * buatan developer; kunci `text` untuk teks yang tetap di-escape, dan `class`
 * untuk kelas tambahan pada sel.
 *
 * @var list<string>                                                        $headers      judul kolom
 * @var list<list<string|int|float|array{text?:string, html?:string, class?:string}>> $rows baris data
 * @var string                                                              $emptyMessage pesan saat data kosong
 * @var string                                                              $caption      keterangan tabel (opsional)
 */
$headers      = array_values($headers ?? []);
$rows         = $rows ?? [];
$emptyMessage = $emptyMessage ?? 'Tidak ada data.';
$caption      = $caption ?? '';
?>
<div class="table-responsive">
    <table class="table table-sm table-striped table-hover align-middle mb-0">
        <?php if ($caption !== ''): ?>
            <caption><?= esc($caption) ?></caption>
        <?php endif; ?>
        <thead class="table-light">
            <tr>
                <?php foreach ($headers as $header): ?>
                    <th scope="col"><?= esc((string) $header) ?></th>
                <?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
            <?php if ($rows === []): ?>
                <tr>
                    <td class="text-center text-body-secondary py-4" colspan="<?= count($headers) > 0 ? count($headers) : 1 ?>">
                        <?= esc((string) $emptyMessage) ?>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <?php foreach ($row as $cell): ?>
                            <?php
                            $cellHtml  = '';
                            $cellClass = '';

                            if (is_array($cell)) {
                                $cellClass = isset($cell['class']) ? (string) $cell['class'] : '';
                                $cellHtml  = array_key_exists('html', $cell)
                                    ? (string) $cell['html']
                                    : esc((string) ($cell['text'] ?? ''));
                            } else {
                                $cellHtml = esc((string) $cell);
                            }
                            ?>
                            <td<?= $cellClass !== '' ? ' class="' . esc($cellClass, 'attr') . '"' : '' ?>><?= $cellHtml ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>
