<?php

declare(strict_types=1);

namespace App\Libraries\Spreadsheet;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Pembaca dan penulis berkas XLSX (.xlsx) minimal tanpa dependency eksternal.
 *
 * Layer: Library. Hanya menangani serialisasi dan deserialisasi struktur XLSX
 * (zip berisi XML) agar fitur impor jadwal dapat menerima file Excel asli
 * (baik yang disimpan aplikasi ini maupun disimpan ulang oleh Microsoft Excel /
 * LibreOffice / openpyxl) tanpa menambah paket Composer baru.
 *
 * Batasan yang disengaja:
 * - hanya membaca sheet pertama berdasarkan urutan pada `workbook.xml`;
 * - sel string dibaca dari `inlineStr`, `sharedStrings` (`t="s"`), atau `<v>`;
 * - tidak mengevaluasi rumus (formula) dan tidak mengubah serial angka tanggal
 *   Excel menjadi string tanggal (ditangani pemanggil bila diperlukan).
 */
final class SimpleXlsx
{
    /** Namespace utama SpreadsheetML. */
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    /** Namespace relasi dokumen Office. */
    private const NS_DOC_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** Namespace paket relasi OPC. */
    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** MIME standar file .xlsx. */
    public const MIME_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** Batas ukuran XML worksheet setelah diekstrak (32 MB) untuk mencegah zip bomb. */
    private const MAX_SHEET_XML_BYTES = 33554432;

    /** Batas ukuran XML shared strings setelah diekstrak (16 MB). */
    private const MAX_SHARED_XML_BYTES = 16777216;

    /**
     * Membuat berkas XLSX multi-sheet di direktori sementara sistem.
     *
     * String ditulis sebagai `inlineStr` agar tidak perlu tabel shared strings
     * terpisah dan tetap kompatibel dengan Microsoft Excel maupun openpyxl.
     * File temporary hasil `tempnam` dibersihkan setelah rename berhasil/gagal.
     *
     * @param list<array{name?: string, rows?: list<list<string|int|float|null>>, columnWidths?: list<float|int>}> $sheets definisi sheet berurutan
     *
     * @return string path absolut file `.xlsx` sementara; pemanggil wajib menghapusnya setelah dipakai
     *
     * @throws RuntimeException bila file sementara atau arsip zip gagal dibuat
     *
     * Contoh: SimpleXlsx::write([['name' => 'Jadwal', 'rows' => [['A1', 'B1'], ['x', 5]]]]);
     */
    public static function write(array $sheets): string
    {
        if ($sheets === []) {
            throw new RuntimeException('Minimal satu sheet harus diberikan untuk membuat XLSX.');
        }

        $base = tempnam(sys_get_temp_dir(), 'xlsx_');
        if ($base === false) {
            throw new RuntimeException('Gagal membuat berkas sementara untuk XLSX.');
        }

        $path = $base . '.xlsx';
        if (! @rename($base, $path)) {
            @unlink($base);

            throw new RuntimeException('Gagal menyiapkan nama berkas XLSX sementara.');
        }

        $entries = self::normalizeEntries($sheets);

        $zip    = new ZipArchive();
        $opened = $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($opened !== true) {
            @unlink($path);

            throw new RuntimeException('Gagal membuka arsip zip untuk menulis XLSX.');
        }

        $zip->addFromString('[Content_Types].xml', self::contentTypesXml($entries));
        $zip->addFromString('_rels/.rels', self::rootRelsXml());
        $zip->addFromString('xl/workbook.xml', self::workbookXml($entries));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml($entries));
        $zip->addFromString('xl/styles.xml', self::stylesXml());

        foreach ($entries as $entry) {
            $zip->addFromString($entry['path'], self::sheetXml($entry['rows'], $entry['widths']));
        }

        if (! $zip->close()) {
            @unlink($path);

            throw new RuntimeException('Gagal menyelesaikan penulisan arsip XLSX.');
        }

        return $path;
    }

    /**
     * Membaca sheet pertama sebuah berkas XLSX menjadi matriks string padat.
     *
     * Baris dan kolom ditempatkan sesuai nomor referensinya (mis. `B7` berarti
     * indeks baris 6, kolom 1) sehingga sel kosong yang tidak ditulis tag `<c>`
     * tetap menghasilkan posisi kolom yang benar. Baris kosong di akhir file
     * dipangkas, sedangkan baris kosong di tengah tetap dipertahankan.
     *
     * @param string $filePath path file `.xlsx` yang dapat dibaca
     *
     * @return list<list<string|null>> matriks baris (indeks 0 = baris 1 Excel)
     *
     * @throws RuntimeException bila file bukan XLSX valid atau XML tidak dapat dibaca
     *
     * Contoh: readFirstSheet('/tmp/jadwal.xlsx') => [['Bulan', '2026-12'], ['employee_id', ...]].
     */
    public static function readFirstSheet(string $filePath): array
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException('Berkas Excel tidak ditemukan atau tidak dapat dibaca.');
        }

        $zip    = new ZipArchive();
        $opened = $zip->open($filePath);
        if ($opened !== true) {
            throw new RuntimeException('Berkas Excel tidak dapat dibuka. Pastikan format .xlsx valid.');
        }

        try {
            $shared    = self::readSharedStrings($zip);
            $sheetPath = self::resolveFirstSheetPath($zip);
            $xml       = self::readZipEntryLimited($zip, $sheetPath, self::MAX_SHEET_XML_BYTES);
        } finally {
            $zip->close();
        }

        return self::parseSheetXml($xml, $shared);
    }

    /**
     * Menormalkan definisi sheet menjadi struktur internal untuk penulisan XML.
     *
     * @param list<array{name?: string, rows?: list<list<string|int|float|null>>, columnWidths?: list<float|int>}> $sheets input sheet
     *
     * @return list<array{name: string, rows: list<list<string|int|float|null>>, widths: list<float>, rId: string, sheetId: int, path: string, relPath: string}> entri ternormalisasi
     */
    private static function normalizeEntries(array $sheets): array
    {
        $entries = [];
        foreach ($sheets as $index => $sheet) {
            $num     = $index + 1;
            $rawName = trim((string) ($sheet['name'] ?? ''));
            $name    = self::safeSheetName($rawName !== '' ? $rawName : 'Sheet' . $num);

            $entries[] = [
                'name'    => $name,
                'rows'    => $sheet['rows'] ?? [],
                'widths'  => array_map(static fn (float|int $w): float => (float) $w, $sheet['columnWidths'] ?? []),
                'rId'     => 'rId' . $num,
                'sheetId' => $num,
                'path'    => 'xl/worksheets/sheet' . $num . '.xml',
                'relPath' => 'worksheets/sheet' . $num . '.xml',
            ];
        }

        return $entries;
    }

    /**
     * Membersihkan nama sheet dari karakter terlarang Excel dan membatasi panjang maksimum 31 karakter.
     *
     * @param string $name nama sheet mentah
     *
     * @return string nama sheet valid (maksimal 31 karakter)
     */
    private static function safeSheetName(string $name): string
    {
        $clean = preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $name) ?? $name;
        $clean = trim($clean);

        return mb_substr($clean !== '' ? $clean : 'Sheet', 0, 31);
    }

    /**
     * Mengurai isi XML worksheet menjadi matriks string dua dimensi.
     *
     * Menggunakan `DOMXPath` agar atribut tanpa namespace (`r`, `t`) terbaca
     * dengan benar pada elemen yang berada di dalam namespace default Excel.
     *
     * @param string       $xml    isi XML worksheet
     * @param list<string> $shared tabel shared strings
     *
     * @return list<list<string|null>> matriks nilai sel
     *
     * @throws RuntimeException bila XML rusak atau tidak berisi elemen worksheet
     */
    private static function parseSheetXml(string $xml, array $shared): array
    {
        $xpath = self::xpathFromXml($xml, 'Format XML sheet Excel tidak valid.');
        $xpath->registerNamespace('a', self::NS_MAIN);

        $rowNodes = $xpath->query('//a:sheetData/a:row');
        if ($rowNodes === false) {
            throw new RuntimeException('Struktur sheet Excel tidak dikenali.');
        }

        /** @var array<int, array<int, string|null>> $cellsByRow */
        $cellsByRow = [];
        $maxRow     = 0;
        $maxCol     = 0;

        foreach ($rowNodes as $rowNode) {
            if (! $rowNode instanceof DOMElement) {
                continue;
            }

            $rowAttr = (int) $rowNode->getAttribute('r');
            $cells   = $xpath->query('./a:c', $rowNode);
            if ($cells === false) {
                continue;
            }

            $colFallback = 0;
            foreach ($cells as $cellNode) {
                if (! $cellNode instanceof DOMElement) {
                    continue;
                }

                $ref      = $cellNode->getAttribute('r');
                $colIndex = $ref !== '' ? self::columnIndexFromRef($ref) : $colFallback;
                $colFallback = max($colFallback + 1, $colIndex + 1);

                if ($colIndex < 0 || $colIndex > 16383) {
                    continue;
                }

                $rowIndex = $rowAttr > 0 ? $rowAttr - 1 : count($cellsByRow);

                $cellsByRow[$rowIndex][$colIndex] = self::readCellValue($xpath, $cellNode, $shared);
                $maxRow = max($maxRow, $rowIndex + 1);
                $maxCol = max($maxCol, $colIndex + 1);
            }
        }

        if ($maxRow === 0 || $maxCol === 0) {
            return [];
        }

        $matrix = [];
        for ($r = 0; $r < $maxRow; $r++) {
            $row = [];
            for ($c = 0; $c < $maxCol; $c++) {
                $row[] = $cellsByRow[$r][$c] ?? null;
            }
            $matrix[] = $row;
        }

        while ($matrix !== [] && self::isEmptyRow($matrix[array_key_last($matrix)])) {
            array_pop($matrix);
        }

        return $matrix;
    }

    /**
     * Memeriksa apakah seluruh sel pada satu baris kosong (null atau string kosong).
     *
     * @param list<string|null> $row baris matriks
     *
     * @return bool true bila tidak ada nilai berarti pada baris tersebut
     */
    private static function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim($value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Membaca nilai satu sel `<c>` sesuai tipe datanya (`inlineStr`, `s`, `b`, atau angka/teks biasa).
     *
     * Untuk `inlineStr` dan shared string berformat rich text (`<r><t>`), seluruh
     * potongan teks digabungkan memakai `textContent` pada wadahnya.
     *
     * @param DOMXPath   $xpath  konteks XPath yang sudah terdaftar namespace `a`
     * @param DOMElement $cell   elemen `<c>`
     * @param list<string> $shared tabel shared strings
     *
     * @return string|null nilai string sel, atau null bila sel tidak memiliki nilai
     */
    private static function readCellValue(DOMXPath $xpath, DOMElement $cell, array $shared): ?string
    {
        $type = $cell->getAttribute('t');

        if ($type === 'inlineStr') {
            $isList = $xpath->query('./a:is', $cell);
            $isNode = $isList !== false ? $isList->item(0) : null;

            return $isNode instanceof DOMElement ? $isNode->textContent : null;
        }

        $valueList = $xpath->query('./a:v', $cell);
        $valueNode = $valueList !== false ? $valueList->item(0) : null;
        if (! $valueNode instanceof DOMElement) {
            return null;
        }

        $raw = $valueNode->textContent;
        if ($type === 's') {
            $index = (int) $raw;

            return $shared[$index] ?? '';
        }

        if ($type === 'b') {
            return $raw === '1' ? '1' : '0';
        }

        return $raw;
    }

    /**
     * Membaca tabel `xl/sharedStrings.xml` (bila ada) menjadi daftar string berindeks 0.
     *
     * @param ZipArchive $zip arsip XLSX yang masih terbuka
     *
     * @return list<string> daftar shared string sesuai indeks Excel
     *
     * @throws RuntimeException bila XML shared strings rusak
     */
    private static function readSharedStrings(ZipArchive $zip): array
    {
        $xml = self::readZipEntryLimited($zip, 'xl/sharedStrings.xml', self::MAX_SHARED_XML_BYTES, true);
        if ($xml === null || trim($xml) === '') {
            return [];
        }

        $xpath = self::xpathFromXml($xml, 'Tabel shared strings pada file Excel tidak valid.');
        $xpath->registerNamespace('a', self::NS_MAIN);

        $items = $xpath->query('//a:si');
        if ($items === false) {
            return [];
        }

        $shared = [];
        foreach ($items as $item) {
            if ($item instanceof DOMElement) {
                $shared[] = $item->textContent;
            }
        }

        return $shared;
    }

    /**
     * Menentukan path internal sheet pertama berdasarkan urutan `<sheet>` pada `workbook.xml` dan relasinya.
     *
     * Tidak mengandalkan nama `sheet1.xml` secara buta karena Excel dapat menamai
     * ulang target relasi; sekaligus mencegah path traversal di dalam arsip zip.
     *
     * @param ZipArchive $zip arsip XLSX yang masih terbuka
     *
     * @return string path internal worksheet pertama (mis. `xl/worksheets/sheet1.xml`)
     *
     * @throws RuntimeException bila struktur workbook tidak lengkap atau tidak ditemukan
     */
    private static function resolveFirstSheetPath(ZipArchive $zip): string
    {
        $workbookXml = self::readZipEntryLimited($zip, 'xl/workbook.xml', self::MAX_SHARED_XML_BYTES);
        $relsXml     = self::readZipEntryLimited($zip, 'xl/_rels/workbook.xml.rels', self::MAX_SHARED_XML_BYTES);

        if ($workbookXml === null || $relsXml === null) {
            throw new RuntimeException('Berkas bukan workbook Excel (.xlsx) yang valid.');
        }

        $relsXpath = self::xpathFromXml($relsXml, 'Relasi workbook Excel tidak valid.');
        $relsXpath->registerNamespace('p', self::NS_PKG_REL);
        $relNodes = $relsXpath->query('//p:Relationship');

        /** @var array<string, string> $targetById */
        $targetById = [];
        if ($relNodes !== false) {
            foreach ($relNodes as $rel) {
                if (! $rel instanceof DOMElement) {
                    continue;
                }
                $id     = $rel->getAttribute('Id');
                $target = $rel->getAttribute('Target');
                $type   = $rel->getAttribute('Type');
                if ($id !== '' && $target !== '' && str_ends_with($type, '/worksheet')) {
                    $targetById[$id] = $target;
                }
            }
        }

        $wbXpath = self::xpathFromXml($workbookXml, 'Struktur workbook Excel tidak valid.');
        $wbXpath->registerNamespace('a', self::NS_MAIN);
        $wbXpath->registerNamespace('r', self::NS_DOC_REL);
        $sheetNodes = $wbXpath->query('//a:sheets/a:sheet');
        if ($sheetNodes === false || $sheetNodes->length === 0) {
            throw new RuntimeException('Workbook Excel tidak memiliki sheet.');
        }

        $firstSheet = $sheetNodes->item(0);
        if (! $firstSheet instanceof DOMElement) {
            throw new RuntimeException('Sheet pertama workbook Excel tidak valid.');
        }

        $rid = $firstSheet->getAttributeNS(self::NS_DOC_REL, 'id');
        if ($rid === '' || ! isset($targetById[$rid])) {
            throw new RuntimeException('Relasi sheet pertama pada file Excel tidak ditemukan.');
        }

        $target = $targetById[$rid];
        if (str_starts_with($target, '/')) {
            $target = substr($target, 1);
        } elseif (! str_starts_with($target, 'xl/')) {
            $target = 'xl/' . $target;
        }

        $target = self::normalizeZipPath($target);
        if (! str_starts_with($target, 'xl/') || $zip->locateName($target) === false) {
            throw new RuntimeException('Berkas worksheet pertama tidak ditemukan di dalam arsip Excel.');
        }

        return $target;
    }

    /**
     * Menormalkan segmen `.` dan `..` pada path relatif di dalam zip dengan aman.
     *
     * @param string $path path relatif target sheet dari rels workbook
     *
     * @return string path ternormalisasi tanpa segmen `..` yang lolos
     */
    private static function normalizeZipPath(string $path): string
    {
        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /**
     * Membaca satu entri zip dengan batas ukuran uncompressed untuk mencegah zip bomb.
     *
     * @param ZipArchive $zip        arsip XLSX
     * @param string     $name       nama entri di dalam zip
     * @param int        $maxBytes   batas ukuran maksimum dalam byte
     * @param bool       $optional   true bila entri boleh tidak ada (mengembalikan null)
     *
     * @return string|null isi XML entri, atau null bila opsional dan tidak ada
     *
     * @throws RuntimeException bila entri terlalu besar atau gagal dibaca
     */
    private static function readZipEntryLimited(ZipArchive $zip, string $name, int $maxBytes, bool $optional = false): ?string
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            if ($optional) {
                return null;
            }

            throw new RuntimeException('Komponen internal file Excel tidak lengkap (' . $name . ').');
        }

        $size = (int) $stat['size'];
        if ($size > $maxBytes) {
            throw new RuntimeException('Isi file Excel terlalu besar untuk diproses.');
        }

        $content = $zip->getFromName($name);
        if ($content === false) {
            throw new RuntimeException('Gagal membaca isi komponen file Excel.');
        }

        return $content;
    }

    /**
     * Membuat objek `DOMXPath` dari string XML dengan proteksi non-network (anti-XXE).
     *
     * @param string $xml         isi XML
     * @param string $errorMessage pesan exception bila XML tidak valid
     *
     * @return DOMXPath objek XPath siap pakai
     *
     * @throws RuntimeException bila XML gagal diurai
     */
    private static function xpathFromXml(string $xml, string $errorMessage): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $dom     = new DOMDocument();
        $loaded  = $dom->loadXML($xml, LIBXML_NONET);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw new RuntimeException($errorMessage);
        }

        return new DOMXPath($dom);
    }

    /**
     * Mengubah referensi sel seperti `C12` menjadi indeks kolom 0-based (`2`).
     *
     * @param string $ref referensi sel Excel
     *
     * @return int indeks kolom 0-based, atau -1 bila format tidak valid
     */
    private static function columnIndexFromRef(string $ref): int
    {
        if (preg_match('/^([A-Z]+)/i', $ref, $m) !== 1) {
            return -1;
        }

        $letters = strtoupper($m[1]);
        $index   = 0;
        $length  = strlen($letters);
        for ($i = 0; $i < $length; $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - 64);
        }

        return $index - 1;
    }

    /**
     * Mengubah indeks kolom 0-based menjadi huruf kolom Excel (`0` => `A`, `26` => `AA`).
     *
     * @param int $index indeks kolom 0-based
     *
     * @return string huruf kolom Excel
     */
    private static function columnLetter(int $index): string
    {
        $number = $index + 1;
        $result = '';

        while ($number > 0) {
            $mod    = ($number - 1) % 26;
            $result = chr(65 + $mod) . $result;
            $number = intdiv($number - 1, 26);
        }

        return $result;
    }

    /**
     * Membangun XML worksheet lengkap dengan lebar kolom opsional dan data `<sheetData>`.
     *
     * Nilai integer/float ditulis sebagai sel numerik (`<v>`), sedangkan string
     * non-kosong sebagai `inlineStr` dengan `xml:space="preserve"`. Sel kosong
     * tetap dilewati namun posisinya diperhitungkan dari nomor kolomnya.
     *
     * @param list<list<string|int|float|null>> $rows   baris data
     * @param list<float>                       $widths lebar kolom dalam satuan karakter Excel
     *
     * @return string XML worksheet lengkap
     */
    private static function sheetXml(array $rows, array $widths): string
    {
        $colsXml = '';
        if ($widths !== []) {
            $parts = [];
            foreach ($widths as $i => $width) {
                $col   = $i + 1;
                $parts[] = '<col min="' . $col . '" max="' . $col . '" width="' . self::xmlNumber($width) . '" customWidth="1"/>';
            }
            $colsXml = '<cols>' . implode('', $parts) . '</cols>';
        }

        $rowsXml = '';
        foreach ($rows as $rowIndex => $row) {
            $rowNum   = $rowIndex + 1;
            $cellsXml = '';
            foreach ($row as $colIndex => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $ref = self::columnLetter($colIndex) . $rowNum;
                if (is_int($value) || is_float($value)) {
                    $cellsXml .= '<c r="' . $ref . '"><v>' . self::xmlNumber($value) . '</v></c>';
                } else {
                    $cellsXml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . self::xml($value) . '</t></is></c>';
                }
            }
            $rowsXml .= '<row r="' . $rowNum . '">' . $cellsXml . '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="' . self::NS_MAIN . '" xmlns:r="' . self::NS_DOC_REL . '">'
            . $colsXml
            . '<sheetData>' . $rowsXml . '</sheetData>'
            . '</worksheet>';
    }

    /**
     * Membangun XML `[Content_Types].xml` yang mendaftarkan workbook, styles, dan seluruh worksheet.
     *
     * @param list<array{name: string, rows: list<list<string|int|float|null>>, widths: list<float>, rId: string, sheetId: int, path: string, relPath: string}> $sheets entri sheet
     *
     * @return string XML content types
     */
    private static function contentTypesXml(array $sheets): string
    {
        $overrides = '';
        foreach ($sheets as $sheet) {
            $overrides .= '<Override PartName="/' . $sheet['path'] . '" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . $overrides
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }

    /**
     * Membangun XML `_rels/.rels` yang menunjuk ke `xl/workbook.xml`.
     *
     * @return string XML relasi root paket
     */
    private static function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="' . self::NS_PKG_REL . '">'
            . '<Relationship Id="rId1" Type="' . self::NS_DOC_REL . '/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    /**
     * Membangun XML `xl/workbook.xml` berisi daftar nama sheet dan relasinya.
     *
     * @param list<array{name: string, rows: list<list<string|int|float|null>>, widths: list<float>, rId: string, sheetId: int, path: string, relPath: string}> $sheets entri sheet
     *
     * @return string XML workbook
     */
    private static function workbookXml(array $sheets): string
    {
        $list = '';
        foreach ($sheets as $sheet) {
            $list .= '<sheet name="' . self::xml($sheet['name']) . '" sheetId="' . $sheet['sheetId'] . '" r:id="' . $sheet['rId'] . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="' . self::NS_MAIN . '" xmlns:r="' . self::NS_DOC_REL . '">'
            . '<sheets>' . $list . '</sheets>'
            . '</workbook>';
    }

    /**
     * Membangun XML `xl/_rels/workbook.xml.rels` yang memetakan `rId` ke file worksheet dan styles.
     *
     * @param list<array{name: string, rows: list<list<string|int|float|null>>, widths: list<float>, rId: string, sheetId: int, path: string, relPath: string}> $sheets entri sheet
     *
     * @return string XML relasi workbook
     */
    private static function workbookRelsXml(array $sheets): string
    {
        $rels = '';
        foreach ($sheets as $sheet) {
            $rels .= '<Relationship Id="' . $sheet['rId'] . '" Type="' . self::NS_DOC_REL . '/worksheet" Target="' . $sheet['relPath'] . '"/>';
        }
        $rels .= '<Relationship Id="rIdStyles" Type="' . self::NS_DOC_REL . '/styles" Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="' . self::NS_PKG_REL . '">' . $rels . '</Relationships>';
    }

    /**
     * Membangun XML `xl/styles.xml` minimal lengkap dengan gaya `Normal` bawaan.
     *
     * @return string XML styles
     */
    private static function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="' . self::NS_MAIN . '">'
            . '<fonts count="1"><font><sz val="11"/><name val="Calibri"/><family val="2"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    /**
     * Meng-escape string untuk disisipkan ke dokumen XML 1.0.
     *
     * Karakter kontrol yang tidak sah di XML 1.0 dibuang terlebih dahulu agar
     * seluruh dokumen tetap lolos validasi parser.
     *
     * @param string $value nilai teks mentah
     *
     * @return string teks yang aman di dalam XML
     */
    private static function xml(string $value): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';

        return htmlspecialchars($clean, ENT_XML1 | ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Memformat angka lebar kolom atau nilai numerik tanpa notasi ilmiah yang membingungkan Excel.
     *
     * @param float|int $value angka input
     *
     * @return string representasi string angka
     */
    private static function xmlNumber(float|int $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        $formatted = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');

        return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
    }
}
