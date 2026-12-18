<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\Adms\DeviceUserParser;
use App\Libraries\Adms\DeviceUserParseResult;
use App\Libraries\Adms\DeviceUserRecord;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/**
 * Menguji parser payload USERINFO dari mesin absensi (acceptance T-031).
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.4.
 *
 * @internal
 */
final class DeviceUserParserTest extends CIUnitTestCase
{
    /**
     * Memastikan format posisional TAB terurai lengkap.
     */
    public function testParsesPositionalFixture(): void
    {
        $result = $this->parseFixture('userinfo_valid.txt');

        self::assertCount(3, $result->records);
        self::assertSame([], $result->rejectedLines);

        $first = $result->records[0];
        self::assertSame('1001', $first->pin);
        self::assertSame('Budi', $first->name);
        self::assertSame(0, $first->privilege);

        $second = $result->records[1];
        self::assertSame('1002', $second->pin);
        self::assertSame('Siti Aminah', $second->name);
        self::assertSame(14, $second->privilege);

        $third = $result->records[2];
        self::assertSame('2002', $third->pin);
        self::assertSame('Andi', $third->name);
        self::assertSame(0, $third->privilege);
    }

    /**
     * Memastikan format `key=value` dipahami dan kolom password dibuang.
     */
    public function testParsesKeyValueFixtureWithoutKeepingSecrets(): void
    {
        $result = $this->parseFixture('userinfo_key_value.txt');

        self::assertCount(2, $result->records);
        self::assertSame([], $result->rejectedLines);

        $first = $result->records[0];
        self::assertSame('1001', $first->pin);
        self::assertSame('Budi Santoso', $first->name);
        self::assertSame(0, $first->privilege);
        self::assertSame(['pin', 'name', 'privilege'], array_keys(get_object_vars($first)));
        self::assertStringNotContainsString('1234', implode('|', array_map(
            static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
            get_object_vars($first),
        )));
    }

    /**
     * Memastikan baris rusak ditolak satu per satu tanpa menggagalkan baris lain.
     */
    public function testRejectsBadLinesAndKeepsValidOnes(): void
    {
        $result = $this->parseFixture('userinfo_with_bad_lines.txt');

        self::assertSame(
            ['1002', '1003', '1004'],
            array_map(static fn (DeviceUserRecord $record): string => $record->pin, $result->records),
        );
        self::assertSame([
            "PIN!\tBudi\t0\t1234",
            "PIN=\tName=Tanpa Pin",
            "bad pin\tNama Salah\t0",
        ], $result->rejectedLines);
        self::assertSame(0, $result->records[0]->privilege);
        self::assertNull($result->records[1]->privilege);
        self::assertSame(2, $result->records[2]->privilege);
    }

    /**
     * Memastikan payload LF dan CRLF menghasilkan record yang sama.
     */
    public function testTreatsLfAndCrlfPayloadsEqually(): void
    {
        $lf = "1001\tBudi\t0\n1002\tSiti\t1\n";

        $lfResult   = (new DeviceUserParser())->parse($lf);
        $crlfResult = (new DeviceUserParser())->parse(str_replace("\n", "\r\n", $lf));

        self::assertCount(2, $lfResult->records);
        self::assertSame($this->fingerprints($lfResult), $this->fingerprints($crlfResult));
        self::assertSame([], $crlfResult->rejectedLines);
    }

    /**
     * Memastikan baris kosong dan baris berisi spasi saja diabaikan.
     */
    public function testIgnoresEmptyAndWhitespaceOnlyLines(): void
    {
        $result = (new DeviceUserParser())->parse("\r\n \n\t\n");

        self::assertSame([], $result->records);
        self::assertSame([], $result->rejectedLines);
    }

    /**
     * Memastikan nama kosong menjadi null dan karakter kendali dibuang.
     */
    public function testNormalizesNameAndAllowsEmptyName(): void
    {
        $body = implode("\n", [
            "1001\t\t0",
            "1002\t  Budi\u{0007} Santoso  \t0",
        ]);
        $result = (new DeviceUserParser())->parse($body);

        self::assertCount(2, $result->records);
        self::assertNull($result->records[0]->name);
        self::assertSame('Budi Santoso', $result->records[1]->name);
    }

    /**
     * Memastikan baris `USER PIN=...` dari payload OPERLOG terurai dan record non-USER diabaikan.
     */
    public function testParsesOperlogUserLinesAndIgnoresOtherOperlogRecords(): void
    {
        $body = implode("\r\n", [
            "USER PIN=202309229\tName=BERLIANA KUSUMAWARDANI\tPri=0\tPasswd=1234\tCard=9988\tGrp=1\tTZ=0000000100000000\tVerify=-1",
            "USER PIN=202309230\tName=WINDI ASTRI RAHAYU\tPri=14\tPasswd=\tCard=",
            "FP PIN=201701144\tFID=6\tSize=1232\tValid=1\tTMP=AAAA",
            "USERPIC PIN=555552211\tFileName=555552211.jpg\tSize=100\tContent=BBBB",
            "OPLOG 0\t1\t2026-12-18 13:26:00\t0\t0\t0\t0",
            "USER PIN=!\tName=Rusak",
        ]);

        $parser = new DeviceUserParser();

        self::assertTrue($parser->hasOperlogUsers($body));
        self::assertFalse($parser->hasOperlogUsers("OPERLOG 1\n"));
        self::assertFalse($parser->hasOperlogUsers("FP PIN=1001\tFID=0\tTMP=AAA\n"));

        $result = $parser->parseOperlog($body);

        self::assertCount(2, $result->records);
        self::assertSame('202309229', $result->records[0]->pin);
        self::assertSame('BERLIANA KUSUMAWARDANI', $result->records[0]->name);
        self::assertSame(0, $result->records[0]->privilege);
        self::assertSame('202309230', $result->records[1]->pin);
        self::assertSame('WINDI ASTRI RAHAYU', $result->records[1]->name);
        self::assertSame(14, $result->records[1]->privilege);
        self::assertSame(["USER PIN=!\tName=Rusak"], $result->rejectedLines);
    }

    /**
     * Memastikan baris posisional dengan PIN "USER" tidak rusak oleh penghapusan prefiks.
     */
    public function testKeepsPositionalUserWhenPinEqualsUser(): void
    {
        $result = (new DeviceUserParser())->parse("USER\tBudi\t0");

        self::assertCount(1, $result->records);
        self::assertSame('USER', $result->records[0]->pin);
        self::assertSame('Budi', $result->records[0]->name);
        self::assertSame(0, $result->records[0]->privilege);
    }

    /**
     * Mengurai fixture USERINFO dari folder `tests/_support/adms`.
     *
     * @param string $name nama file fixture
     *
     * @return DeviceUserParseResult hasil parsing
     */
    private function parseFixture(string $name): DeviceUserParseResult
    {
        return (new DeviceUserParser())->parse($this->fixture($name));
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
     * @param DeviceUserParseResult $result hasil parsing
     *
     * @return list<string> kombinasi PIN, nama, dan privilege
     */
    private function fingerprints(DeviceUserParseResult $result): array
    {
        return array_map(
            static fn (DeviceUserRecord $record): string => implode('|', [
                $record->pin,
                (string) $record->name,
                (string) $record->privilege,
            ]),
            $result->records,
        );
    }
}
