<?php

declare(strict_types=1);

namespace App\Libraries\Adms;

use DateTimeImmutable;

/**
 * Parser payload ADMS dari mesin absensi (ATTLOG dan hasil perintah).
 *
 * Layer: Library (PHP murni, tanpa database). Parser bersifat toleran: baris
 * rusak ditolak satu per satu dan tidak pernah menggagalkan seluruh batch
 * (ADMS_PROTOCOL §5.4). Deduplikasi tap bukan tanggung jawab parser karena
 * dijamin kunci unik `raw_logs`.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.4 dan §5.3.
 */
final class AdmsParser
{
    /** Pemisah kolom ATTLOG dari mesin. */
    private const FIELD_SEPARATOR = "\t";

    /** Jumlah kolom minimum: PIN dan waktu tap. */
    private const MIN_FIELDS = 2;

    /** PIN hanya boleh huruf, angka, garis bawah, dan tanda hubung. */
    private const PIN_PATTERN = '/^[A-Za-z0-9_-]{1,20}$/';

    /** Format waktu lokal mesin yang diterima. */
    private const TIME_FORMAT = '!Y-m-d H:i:s';

    /** Format keluaran untuk memastikan waktu diurai secara ketat. */
    private const TIME_OUTPUT_FORMAT = 'Y-m-d H:i:s';

    /** Pola kolom Status dan Verify yang dianggap angka. */
    private const INTEGER_PATTERN = '/^\d+$/';

    /**
     * Mengurai body POST table=ATTLOG menjadi daftar tap.
     *
     * Baris kosong diabaikan, sedangkan baris yang tidak memenuhi aturan
     * dimasukkan ke `rejectedLines` tanpa menghentikan proses.
     *
     * @param string $body isi request; satu tap per baris, kolom dipisah TAB
     *
     * @return AttlogParseResult record valid beserta baris yang ditolak
     *
     * Contoh: "1001\t2026-11-04 07:52:10\t0\t1\t0" => satu record valid.
     */
    public function parseAttlog(string $body): AttlogParseResult
    {
        $records  = [];
        $rejected = [];

        foreach ($this->splitLines($body) as $line) {
            $record = $this->parseAttlogLine($line);

            if (! $record instanceof AttlogRecord) {
                $rejected[] = $line;

                continue;
            }

            $records[] = $record;
        }

        return new AttlogParseResult($records, $rejected);
    }

    /**
     * Mengurai body POST /iclock/devicecmd menjadi daftar hasil perintah.
     *
     * Baris tanpa pasangan `ID`/`Return` yang numerik dilewati karena tidak
     * dapat dipakai memperbarui status perintah.
     *
     * @param string $body satu atau lebih baris berformat ID=<id>&Return=<kode>&CMD=<nama>
     *
     * @return list<array{id: int, returnCode: int}> hasil perintah yang valid
     *
     * Contoh: "ID=101&Return=0&CMD=REBOOT" => [['id' => 101, 'returnCode' => 0]].
     */
    public function parseCommandResults(string $body): array
    {
        $results = [];

        foreach ($this->splitLines($body) as $line) {
            parse_str($line, $fields);

            if (! isset($fields['ID'], $fields['Return'])) {
                continue;
            }

            if (! is_numeric($fields['ID']) || ! is_numeric($fields['Return'])) {
                continue;
            }

            $results[] = [
                'id'         => (int) $fields['ID'],
                'returnCode' => (int) $fields['Return'],
            ];
        }

        return $results;
    }

    /**
     * Memecah teks menjadi baris, memangkas spasi, dan membuang baris kosong.
     *
     * Pola `\R` menangani CRLF, LF, dan CR sekaligus agar payload dari
     * firmware berbeda tetap terbaca.
     *
     * @param string $body teks mentah dari mesin
     *
     * @return list<string> baris tidak kosong yang sudah dipangkas
     */
    private function splitLines(string $body): array
    {
        $lines = preg_split('/\R/', $body) ?: [];

        $trimmed = array_map(
            static fn (string $line): string => trim($line),
            $lines,
        );

        return array_values(array_filter(
            $trimmed,
            static fn (string $line): bool => $line !== '',
        ));
    }

    /**
     * Mengurai satu baris ATTLOG; mengembalikan null bila PIN atau waktu tidak valid.
     *
     * @param string $line satu baris yang sudah dipangkas
     *
     * @return AttlogRecord|null record valid, atau null bila baris harus ditolak
     */
    private function parseAttlogLine(string $line): ?AttlogRecord
    {
        $fields = explode(self::FIELD_SEPARATOR, $line);

        if (count($fields) < self::MIN_FIELDS) {
            return null;
        }

        $pin       = trim($fields[0]);
        $punchTime = $this->parseTime(trim($fields[1]));

        if (preg_match(self::PIN_PATTERN, $pin) !== 1 || ! $punchTime instanceof DateTimeImmutable) {
            return null;
        }

        return new AttlogRecord(
            pin: $pin,
            punchTime: $punchTime,
            statusCode: $this->toNullableInt($fields[2] ?? null),
            verifyType: $this->toNullableInt($fields[3] ?? null),
            workCode: $this->toNullableString($fields[4] ?? null),
            rawLine: $line,
        );
    }

    /**
     * Mengurai waktu dengan format ketat `Y-m-d H:i:s`.
     *
     * Perbandingan hasil format dengan nilai asli menolak tanggal yang
     * dinormalkan PHP (misalnya 2026-02-31) dan angka tanpa nol depan.
     *
     * @param string $value nilai waktu dari mesin
     *
     * @return DateTimeImmutable|null waktu lokal mesin, atau null bila tidak valid
     *
     * Contoh: "2026-11-04 07:52:10" valid; "2026-02-31 08:00:00" ditolak.
     */
    private function parseTime(string $value): ?DateTimeImmutable
    {
        $time = DateTimeImmutable::createFromFormat(self::TIME_FORMAT, $value);

        if (! $time instanceof DateTimeImmutable) {
            return null;
        }

        return $time->format(self::TIME_OUTPUT_FORMAT) === $value ? $time : null;
    }

    /**
     * Mengubah teks numerik menjadi int; nilai lain menjadi null.
     *
     * @param string|null $value nilai kolom opsional dari mesin
     *
     * @return int|null angka bila seluruh teks berupa digit, selain itu null
     */
    private function toNullableInt(?string $value): ?int
    {
        $trimmed = trim((string) $value);

        return preg_match(self::INTEGER_PATTERN, $trimmed) === 1 ? (int) $trimmed : null;
    }

    /**
     * Memangkas teks; string kosong menjadi null.
     *
     * @param string|null $value nilai kolom opsional dari mesin
     *
     * @return string|null teks terpangkas, atau null bila kosong
     */
    private function toNullableString(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
