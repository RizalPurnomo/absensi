<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Menguji komponen tabel reusable (acceptance T-004).
 *
 * @internal
 */
final class TableComponentTest extends CIUnitTestCase
{
    /**
     * Memastikan judul kolom dan sel skalar di-escape.
     */
    public function testEscapesScalarCells(): void
    {
        $html = view('components/table', [
            'headers' => ['Nama', 'Jam'],
            'rows'    => [
                ['<b>Budi</b>', '08:00'],
            ],
        ]);

        self::assertStringContainsString('<th scope="col">Nama</th>', $html);
        self::assertStringContainsString('&lt;b&gt;Budi&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>Budi</b>', $html);
    }

    /**
     * Memastikan sel HTML tepercaya untuk tombol aksi dirender apa adanya.
     */
    public function testRendersTrustedHtmlCell(): void
    {
        $html = view('components/table', [
            'headers' => ['Aksi'],
            'rows'    => [
                [['html' => '<a class="btn btn-sm btn-primary" href="/employees/1">Detail</a>']],
            ],
        ]);

        self::assertStringContainsString('<a class="btn btn-sm btn-primary" href="/employees/1">Detail</a>', $html);
    }

    /**
     * Memastikan tabel kosong menampilkan pesan dan colspan sesuai jumlah kolom.
     */
    public function testShowsEmptyMessageWithCorrectColspan(): void
    {
        $html = view('components/table', [
            'headers'      => ['Nama', 'Departemen', 'Status'],
            'rows'         => [],
            'emptyMessage' => 'Belum ada pegawai.',
        ]);

        self::assertStringContainsString('Belum ada pegawai.', $html);
        self::assertStringContainsString('colspan="3"', $html);
    }
}
