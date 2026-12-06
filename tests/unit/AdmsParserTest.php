<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\Adms\AdmsParser;
use App\Libraries\Adms\AttlogParseResult;
use App\Libraries\Adms\AttlogRecord;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/**
 * Menguji parser payload ADMS terhadap fixture mesin absensi (acceptance T-005).
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.4.
 *
 * @internal
 */
final class AdmsParserTest extends CIUnitTestCase
{
    /**
     * Memastikan seluruh baris valid terurai lengkap beserta kolom opsionalnya.
     */
    public function testParsesValidFixture(): void
    {
        $result = $this->parseFixture('attlog_valid.txt');

        self::assertCount(3, $result->records);
        self::assertSame([], $result->rejectedLines);

        $first = $result->records[0];
        self::assertInstanceOf(AttlogRecord::class, $first);
        self::assertSame('1001', $first->pin);
        self::assertSame('2026-11-04 07:52:10', $first->punchTime->format('Y-m-d H:i:s'));
        self::assertSame(0, $first->statusCode);
        self::assertSame(1, $first->verifyType);
        self::assertSame('0', $first->workCode);
        self::assertSame("1001\t2026-11-04 07:52:10\t0\t1\t0", $first->rawLine);

        $third = $result->records[2];
        self::assertSame('2002', $third->pin);
        self::assertSame(15, $third->verifyType);
        self::assertSame('7', $third->workCode);
    }

    /**
     * Memastikan baris rusak ditolak satu per satu tanpa menggagalkan baris lain.
     */
    public function testRejectsBadLinesAndKeepsValidOnes(): void
    {
        $result = $this->parseFixture('attlog_with_bad_lines.txt');

        self::assertCount(4, $result->records);
        self::assertSame(
            ['1001', '1003', '1005', '1006'],
            array_map(static fn (AttlogRecord $record): string => $record->pin, $result->records),
        );
        self::assertSame([
            "PIN!\t2026-11-04 07:53:00\t0\t1\t0",
            "1002\t2026-02-31 08:00:00\t0\t1\t0",
            'tanpa-tab',
            "1004\t2026-11-04 24:00:00\t0\t1\t0",
        ], $result->rejectedLines);
        self::assertNull($result->records[2]->statusCode);
    }

    /**
     * Memastikan payload LF dan CRLF menghasilkan record yang sama.
     */
    public function testTreatsLfAndCrlfPayloadsEqually(): void
    {
        $lf = "1001\t2026-11-04 07:52:10\t0\t1\t0\n1002\t2026-11-04 08:00:00\t0\t1\t0\n";

        $lfResult   = (new AdmsParser())->parseAttlog($lf);
        $crlfResult = (new AdmsParser())->parseAttlog(str_replace("\n", "\r\n", $lf));

        self::assertCount(2, $lfResult->records);
        self::assertSame($this->fingerprints($lfResult), $this->fingerprints($crlfResult));
        self::assertSame([], $crlfResult->rejectedLines);
    }

    /**
     * Memastikan tanggal yang tidak ada di kalender selalu ditolak.
     */
    public function testRejectsInvalidCalendarDate(): void
    {
        $line  = "1001\t2026-02-31 08:00:00\t0\t1\t0";
        $result = (new AdmsParser())->parseAttlog($line);

        self::assertSame([], $result->records);
        self::assertSame([$line], $result->rejectedLines);
    }

    /**
     * Memastikan baris kosong dan baris berisi spasi saja diabaikan.
     */
    public function testIgnoresEmptyAndWhitespaceOnlyLines(): void
    {
        $result = (new AdmsParser())->parseAttlog("\r\n \n\t\n");

        self::assertSame([], $result->records);
        self::assertSame([], $result->rejectedLines);
    }

    /**
     * Memastikan kolom opsional yang hilang atau tidak numerik menjadi null.
     */
    public function testOptionalColumnsBecomeNullWhenMissingOrInvalid(): void
    {
        $body = implode("\n", [
            "1001\t2026-11-04 07:52:10",
            "1002\t2026-11-04 07:53:00\tX\t-1\t   ",
            "1003\t2026-11-04 07:54:00\t12\t3\t  A1  ",
        ]);
        $result = (new AdmsParser())->parseAttlog($body);

        self::assertCount(3, $result->records);
        self::assertNull($result->records[0]->statusCode);
        self::assertNull($result->records[0]->verifyType);
        self::assertNull($result->records[0]->workCode);
        self::assertNull($result->records[1]->statusCode);
        self::assertNull($result->records[1]->verifyType);
        self::assertNull($result->records[1]->workCode);
        self::assertSame(12, $result->records[2]->statusCode);
        self::assertSame(3, $result->records[2]->verifyType);
        self::assertSame('A1', $result->records[2]->workCode);
    }

    /**
     * Memastikan baris ganda tetap diteruskan agar dedup terjadi di database.
     */
    public function testKeepsDuplicateLinesForDatabaseDedup(): void
    {
        $result = $this->parseFixture('attlog_duplicate.txt');

        self::assertCount(2, $result->records);
        self::assertSame([], $result->rejectedLines);
        self::assertSame(
            $this->fingerprints($result)[0],
            $this->fingerprints($result)[1],
        );
    }

    /**
     * Memastikan hasil perintah hanya memuat baris ID/Return yang numerik.
     */
    public function testParsesCommandResultsFixture(): void
    {
        $results = (new AdmsParser())->parseCommandResults($this->fixture('devicecmd_result.txt'));

        self::assertSame([
            ['id' => 101, 'returnCode' => 0],
            ['id' => 102, 'returnCode' => 1],
        ], $results);
    }

    /**
     * Mengurai fixture ATTLOG dari folder `tests/_support/adms`.
     *
     * @param string $name nama file fixture
     *
     * @return AttlogParseResult hasil parsing
     */
    private function parseFixture(string $name): AttlogParseResult
    {
        return (new AdmsParser())->parseAttlog($this->fixture($name));
    }

    /**
     * Membaca isi fixture sebagai teks mentah.
     *
     * @param string $name nama file fixture
     *
     * @return string isi fixture
     *
     * @throws RuntimeException bila fixture tidak dapat dibaca
     */
    private function fixture(string $name): string
    {
        $path     = SUPPORTPATH . 'adms/' . $name;
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException('Fixture tidak dapat dibaca: ' . $path);
        }

        return $contents;
    }

    /**
     * Membuat sidik jari record untuk membandingkan dua hasil parsing.
     *
     * @param AttlogParseResult $result hasil parsing
     *
     * @return list<string> kombinasi PIN dan waktu tap
     */
    private function fingerprints(AttlogParseResult $result): array
    {
        return array_map(
            static fn (AttlogRecord $record): string => $record->pin . '|' . $record->punchTime->format('Y-m-d H:i:s'),
            $result->records,
        );
    }
}
