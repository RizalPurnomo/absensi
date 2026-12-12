<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Domain\Report\CsvExport;
use CodeIgniter\HTTP\DownloadResponse;
use RuntimeException;

/**
 * Respons unduhan CSV yang ditulis baris per baris.
 *
 * Layer: Library (HTTP). Berkas CSV memakai UTF-8 BOM agar Excel membaca
 * karakter dengan benar, pemisah koma, dan akhir baris CRLF. Saat dikirim ke
 * browser, baris ditulis per potongan lalu di-flush sehingga seluruh hasil
 * tidak pernah ditampung di memori. `getBody()` menyusun isi penuh hanya untuk
 * pengujian dan pemeriksaan oleh framework.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.4 (Export CSV).
 */
final class CsvResponse extends DownloadResponse
{
    /** UTF-8 Byte Order Mark agar Excel mendeteksi encoding dengan benar. */
    private const BOM = "\xEF\xBB\xBF";

    /** Akhir baris CSV yang dikenali Excel di Windows. */
    private const LINE_ENDING = "\r\n";

    /** Jumlah baris yang ditampung sebelum di-flush ke browser. */
    private const FLUSH_ROWS = 100;

    /** Nama berkas unduhan; disimpan terpisah karena properti induk privat. */
    private string $downloadName;

    /** Teks baris pertama CSV.
     *
     * @var list<string>
     */
    private array $columnHeaders;

    /** Baris data yang di-stream.
     *
     * @var iterable<int, list<string>>
     */
    private iterable $rows;

    /** Cache isi penuh untuk pengujian; null berarti belum disusun. */
    private ?string $content = null;

    /**
     * @param string                      $filename nama berkas unduhan
     * @param list<string>                $headers  teks baris pertama CSV
     * @param iterable<int, list<string>> $rows     baris data yang di-stream
     */
    public function __construct(string $filename, array $headers, iterable $rows)
    {
        parent::__construct($filename, false);

        $this->downloadName  = $filename;
        $this->columnHeaders = $headers;
        $this->rows          = $rows;

        $this->buildHeaders();
    }

    /**
     * Membuat respons CSV dari deskripsi ekspor service.
     *
     * @param CsvExport $export nama berkas, header, dan baris hasil laporan
     *
     * @return self respons unduhan CSV
     */
    public static function fromExport(CsvExport $export): self
    {
        return new self($export->filename, $export->headers, $export->rows);
    }

    /**
     * Menyusun seluruh isi CSV untuk pemeriksaan tanpa mengirim ke browser.
     *
     * Dipakai `TestResponse` dan framework; hasilnya di-cache agar generator
     * satu-kali-pakai tidak habis saat diakses berulang.
     *
     * @return string isi CSV lengkap termasuk BOM
     */
    public function getBody(): string
    {
        if ($this->content === null) {
            $content = self::BOM . $this->encodeRow($this->columnHeaders);

            foreach ($this->rows as $row) {
                $content .= $this->encodeRow($row);
            }

            $this->content = $content;
        }

        return $this->content;
    }

    /**
     * Menulis isi CSV ke browser per potongan baris.
     *
     * @return self respons ini setelah seluruh baris ditulis
     */
    public function sendBody(): self
    {
        if ($this->content !== null) {
            echo $this->content;

            return $this;
        }

        $buffer = self::BOM . $this->encodeRow($this->columnHeaders);
        $count  = 0;

        foreach ($this->rows as $row) {
            $buffer .= $this->encodeRow($row);
            $count++;

            if ($count % self::FLUSH_ROWS !== 0) {
                continue;
            }

            echo $buffer;
            flush();
            $buffer = '';
        }

        if ($buffer !== '') {
            echo $buffer;
            flush();
        }

        return $this;
    }

    /**
     * Menetapkan header unduhan tanpa `Content-Length` agar respons di-stream.
     */
    public function buildHeaders(): void
    {
        $safeName = addslashes($this->downloadName);

        $this->setHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->setHeader('Content-Disposition', 'attachment; filename="' . $safeName . '"');
        $this->setHeader('Cache-Control', 'no-store');
    }

    /**
     * Mengubah satu baris sel menjadi teks CSV sesuai aturan `fputcsv`.
     *
     * @param list<string> $values sel baris yang sudah diformat
     *
     * @return string satu baris CSV beserta akhir baris CRLF
     */
    private function encodeRow(array $values): string
    {
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            throw new RuntimeException('Tidak dapat membuka stream sementara untuk CSV.');
        }

        fputcsv($stream, $values, ',', '"', '', self::LINE_ENDING);
        rewind($stream);

        $line = stream_get_contents($stream);

        fclose($stream);

        return $line === false ? self::LINE_ENDING : $line;
    }
}
