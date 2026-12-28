<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\Spreadsheet\SimpleXlsx;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;
use ZipArchive;

/**
 * Menguji pembaca dan penulis XLSX minimal `SimpleXlsx` (impor jadwal T-042).
 *
 * Cakupan: round-trip karakter khusus/angka/posisi sel, sharedStrings,
 * pemilihan sheet pertama via relasi workbook, penolakan berkas non-XLSX,
 * proteksi path traversal, dan batas ukuran XML (anti zip bomb).
 *
 * @internal
 */
final class SimpleXlsxTest extends CIUnitTestCase
{
    /** @var list<string> File sementara yang dibuat selama tes. */
    private array $tempFiles = [];

    /**
     * Menghapus seluruh file sementara yang dibuat dalam satu tes.
     */
    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempFiles = [];

        parent::tearDown();
    }

    /**
     * Round-trip menjaga karakter khusus, spasi di tepi, string angka berawalan nol,
     * tipe numerik, posisi kolom non-kontigu, dan pemangkasan baris kosong di akhir.
     */
    public function testWriteReadRoundTripPreservesValuesAndColumnPositions(): void
    {
        $path = $this->writeTemp([
            [
                'name' => 'Jadwal',
                'rows' => [
                    ['Bulan', '2026-12'],
                    [],
                    ['Ket', 'a & b <c> "q" \'s\' § — 100%', '  spasi tepi  '],
                    ['Angka', '00123', 42, 12.5, -7],
                    ['Gap', null, 'Kolom C', '', 'Kolom E'],
                    [],
                    [],
                ],
            ],
        ]);

        $matrix = SimpleXlsx::readFirstSheet($path);

        self::assertCount(5, $matrix, 'Dua baris kosong di akhir harus dipangkas.');
        self::assertSame(['Bulan', '2026-12'], array_slice($matrix[0], 0, 2));
        self::assertSame([null, null], array_slice($matrix[1], 0, 2));
        self::assertSame('a & b <c> "q" \'s\' § — 100%', $matrix[2][1]);
        self::assertSame('  spasi tepi  ', $matrix[2][2]);
        self::assertSame('00123', $matrix[3][1], 'String berawalan nol tidak boleh berubah menjadi angka.');
        self::assertSame('42', $matrix[3][2]);
        self::assertSame('12.5', $matrix[3][3]);
        self::assertSame('-7', $matrix[3][4]);
        self::assertNull($matrix[4][1]);
        self::assertSame('Kolom C', $matrix[4][2]);
        self::assertNull($matrix[4][3]);
        self::assertSame('Kolom E', $matrix[4][4]);
    }

    /**
     * Hanya sheet pertama yang dibaca sesuai urutan pada workbook.xml, bukan nama file zip.
     */
    public function testReadsOnlyFirstSheetResolvedThroughWorkbookRelationships(): void
    {
        $path = $this->writeTemp([
            ['name' => 'Jadwal', 'rows' => [['DARI_SHEET_1', 1]]],
            ['name' => 'Referensi Shift', 'rows' => [['DARI_SHEET_2', 2]]],
        ]);

        $matrix = SimpleXlsx::readFirstSheet($path);
        self::assertSame('DARI_SHEET_1', $matrix[0][0]);

        // Tulis ulang relasi workbook agar sheet pertama menunjuk sheet2.xml.
        $this->replaceZipEntries($path, [
            'xl/_rels/workbook.xml.rels' => $this->workbookRelsXml('worksheets/sheet2.xml', 'worksheets/sheet1.xml'),
        ]);
        $swapped = SimpleXlsx::readFirstSheet($path);
        self::assertSame('DARI_SHEET_2', $swapped[0][0]);

        // Target absolut `/xl/worksheets/sheet2.xml` juga didukung.
        $this->replaceZipEntries($path, [
            'xl/_rels/workbook.xml.rels' => $this->workbookRelsXml('/xl/worksheets/sheet2.xml'),
        ]);
        $absolute = SimpleXlsx::readFirstSheet($path);
        self::assertSame('DARI_SHEET_2', $absolute[0][0]);
    }

    /**
     * Membaca sel `t="s"` (sharedStrings termasuk rich text), `t="b"`, cache `<v>` rumus,
     * dan indeks sharedStrings yang di luar jangkauan.
     */
    public function testReadsSharedStringsRichTextBooleanAndFormulaCache(): void
    {
        $path = $this->writeTemp([
            ['name' => 'Jadwal', 'rows' => [['dummy']]],
        ]);

        $ns   = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $sharedXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<sst xmlns="' . $ns . '" count="2" uniqueCount="2">'
            . '<si><t>PAGI &amp; JADWAL</t></si>'
            . '<si><r><t>Ter</t></r><r><t xml:space="preserve"> lambat</t></r></si>'
            . '</sst>';

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="' . $ns . '"><sheetData>'
            . '<row r="1">'
            . '<c r="A1" t="s"><v>0</v></c>'
            . '<c r="B1" t="s"><v>1</v></c>'
            . '<c r="C1" t="b"><v>1</v></c>'
            . '<c r="D1" t="b"><v>0</v></c>'
            . '<c r="E1"><f>2+3</f><v>5</v></c>'
            . '<c r="F1" t="s"><v>99</v></c>'
            . '</row>'
            . '<row r="3"><c r="B3"><v>46361</v></c><c r="C3"><f>A1</f></c></row>'
            . '</sheetData></worksheet>';

        $this->replaceZipEntries($path, [
            'xl/sharedStrings.xml'      => $sharedXml,
            'xl/worksheets/sheet1.xml'  => $sheetXml,
        ]);

        $matrix = SimpleXlsx::readFirstSheet($path);
        self::assertSame('PAGI & JADWAL', $matrix[0][0]);
        self::assertSame('Ter lambat', $matrix[0][1]);
        self::assertSame('1', $matrix[0][2]);
        self::assertSame('0', $matrix[0][3]);
        self::assertSame('5', $matrix[0][4], 'Nilai cache <v> pada sel formula dibaca tanpa mengevaluasi rumus.');
        self::assertSame('', $matrix[0][5]);

        self::assertCount(3, $matrix, 'Baris kosong di tengah dipertahankan sesuai nomor baris.');
        self::assertSame([null, '46361', null, null, null, null], $matrix[2]);
    }

    /**
     * Nama sheet dengan karakter terlarang dibersihkan dan panjangnya dibatasi 31 karakter.
     */
    public function testSanitizesInvalidSheetNamesAndDefaultsEmptyList(): void
    {
        $path = $this->writeTemp([
            ['name' => 'Jadwal/[Des]*?:\\NamaSangatPanjangMelebihiTigaPuluhSatuKarakter', 'rows' => [['OK']]],
            ['name' => '', 'rows' => [['KEDUA']]],
        ]);

        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        $workbookXml = (string) $zip->getFromName('xl/workbook.xml');
        $zip->close();

        self::assertStringNotContainsString('name="Jadwal/', $workbookXml);
        self::assertMatchesRegularExpression('/name="([^"]{1,31})"/', $workbookXml);
        self::assertStringContainsString('name="Sheet2"', $workbookXml);
        self::assertSame('OK', SimpleXlsx::readFirstSheet($path)[0][0]);
    }

    /**
     * Menolak daftar sheet kosong saat menulis XLSX.
     */
    public function testWriteRejectsEmptySheetList(): void
    {
        $this->expectException(RuntimeException::class);
        SimpleXlsx::write([]);
    }

    /**
     * Menolak file yang tidak ada, bukan zip, zip tanpa workbook, maupun XML rusak.
     */
    public function testRejectsInvalidFilesWithRuntimeException(): void
    {
        $plain = $this->tempPath();
        file_put_contents($plain, 'bukan zip sama sekali');
        $this->expectReadThrows($plain);

        // Zip valid tetapi tidak memiliki xl/workbook.xml.
        $noWb = $this->tempPath() . '.xlsx';
        $zip  = new ZipArchive();
        self::assertTrue($zip->open($noWb, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('hello.txt', 'isi');
        $zip->close();
        @unlink($this->tempPath());
        $this->tempFiles[] = $noWb;
        $this->expectReadThrows($noWb);

        // Workbook ada tetapi XML sheet rusak (tidak tertutup).
        $badXml = $this->writeTemp([['name' => 'A', 'rows' => [['x']]]]);
        $this->replaceZipEntries($badXml, [
            'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row r="1"><c r="A1">',
        ]);
        $this->expectReadThrows($badXml);
    }

    /**
     * Menolak relasi target sheet yang mengarah keluar direktori `xl/` (path traversal).
     */
    public function testRejectsPathTraversalInWorkbookRelationships(): void
    {
        $path = $this->writeTemp([['name' => 'Jadwal', 'rows' => [['x']]]]);

        foreach (['../../evil.xml', '/../evil.xml'] as $target) {
            $rels = $this->workbookRelsXml($target);
            // Ganti rId pertama agar dipakai sheet pertama.
            $this->replaceZipEntries($path, ['xl/_rels/workbook.xml.rels' => $rels]);
            $this->expectReadThrows($path);
        }
    }

    /**
     * Menolak entri XML worksheet yang ukuran uncompressed-nya melebihi batas anti zip bomb.
     */
    public function testRejectsOversizedUncompressedWorksheetXml(): void
    {
        $path = $this->writeTemp([['name' => 'Jadwal', 'rows' => [['x']]]]);

        $hugeRow = '<row r="1">' . str_repeat('<c r="A1"><v>1</v></c>', 1600000) . '</row>';
        self::assertGreaterThan(33554432, strlen($hugeRow));

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>' . $hugeRow . '</sheetData></worksheet>';

        $this->replaceZipEntries($path, ['xl/worksheets/sheet1.xml' => $sheetXml], ZipArchive::CM_DEFLATE);
        $this->expectReadThrows($path);
    }

    /**
     * Menghasilkan path file sementara unik dan mendaftarkannya untuk dihapus.
     *
     * @return string path file sementara (belum tentu berekstensi .xlsx)
     */
    private function tempPath(): string
    {
        $base = tempnam(sys_get_temp_dir(), 'sxlsx_test_');
        self::assertIsString($base);
        $this->tempFiles[] = $base;

        return $base;
    }

    /**
     * Menulis XLSX sementara dan mencatat path untuk dibersihkan di tearDown.
     *
     * @param list<array{name?: string, rows?: list<list<string|int|float|null>>}> $sheets definisi sheet
     *
     * @return string path file `.xlsx`
     */
    private function writeTemp(array $sheets): string
    {
        $path             = SimpleXlsx::write($sheets);
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * Mengganti/menambah entri di dalam arsip zip XLSX.
     *
     * @param string              $path      path file `.xlsx`
     * @param array<string, string> $entries peta nama entri => isi baru
     * @param int                 $method    metode kompresi ZipArchive
     */
    private function replaceZipEntries(string $path, array $entries, int $method = ZipArchive::CM_DEFAULT): void
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
            $zip->setCompressionName($name, $method);
        }
        self::assertTrue($zip->close());
    }

    /**
     * Memastikan `readFirstSheet` melempar RuntimeException untuk path yang diberikan.
     *
     * @param string $path path file yang diuji
     */
    private function expectReadThrows(string $path): void
    {
        try {
            SimpleXlsx::readFirstSheet($path);
            self::fail('readFirstSheet seharusnya melempar RuntimeException untuk: ' . $path);
        } catch (RuntimeException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }

    /**
     * Membangun XML relasi workbook sederhana dengan target sheet yang dapat diatur.
     *
     * @param string      $firstTarget  target untuk rId1
     * @param string|null $secondTarget target opsional untuk rId2
     *
     * @return string XML relasi workbook
     */
    private function workbookRelsXml(string $firstTarget, ?string $secondTarget = null): string
    {
        $rels = '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="'
            . htmlspecialchars($firstTarget, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '"/>';

        if ($secondTarget !== null) {
            $rels .= '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="'
                . htmlspecialchars($secondTarget, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels . '</Relationships>';
    }
}
