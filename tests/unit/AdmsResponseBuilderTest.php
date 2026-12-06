<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\Adms\AdmsResponseBuilder;
use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;

/**
 * Menguji penyusun respons protokol ADMS (acceptance T-005).
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.3.
 *
 * @internal
 */
final class AdmsResponseBuilderTest extends CIUnitTestCase
{
    /**
     * Memastikan balasan generik sesuai protokol.
     */
    public function testBuildsOkAndErrorResponses(): void
    {
        $builder = new AdmsResponseBuilder();

        self::assertSame('OK', $builder->ok());
        self::assertSame('ERROR', $builder->error());
    }

    /**
     * Memastikan konfigurasi handshake lengkap dan memakai pemisah CRLF.
     */
    public function testBuildsHandshakeConfiguration(): void
    {
        $expected = implode("\r\n", [
            'GET OPTION FROM: TEST001',
            'ATTLOGStamp=100',
            'OPERLOGStamp=None',
            'ATTPHOTOStamp=None',
            'ErrorDelay=60',
            'Delay=30',
            'TransInterval=1',
            'TransFlag=TransData AttLog OpLog',
            'TimeZone=7',
            'Realtime=1',
            'Encrypt=None',
        ]);

        $response = (new AdmsResponseBuilder())->handshake('TEST001', '100', null, 7);

        self::assertSame($expected, $response);
    }

    /**
     * Memastikan stamp kosong atau tidak aman diganti `None`.
     */
    public function testHandshakeUsesNoneForMissingOrUnsafeStamps(): void
    {
        $response = (new AdmsResponseBuilder())->handshake('TEST001', '', "100\r\nX", 7);

        self::assertStringContainsString("ATTLOGStamp=None\r\n", $response);
        self::assertStringContainsString('OPERLOGStamp=None', $response);
    }

    /**
     * Memastikan serial number dengan karakter terlarang ditolak.
     */
    public function testHandshakeRejectsInvalidSerialNumber(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new AdmsResponseBuilder())->handshake('TEST 001', null, null, 7);
    }

    /**
     * Memastikan offset zona waktu di luar rentang wajar ditolak.
     */
    public function testHandshakeRejectsInvalidTimezoneOffset(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new AdmsResponseBuilder())->handshake('TEST001', null, null, 15);
    }

    /**
     * Memastikan perintah memakai format `C:<id>:<perintah>`.
     */
    public function testBuildsCommandResponse(): void
    {
        self::assertSame('C:101:REBOOT', (new AdmsResponseBuilder())->command(101, 'REBOOT'));
    }

    /**
     * Memastikan spasi dan baris baru pada teks perintah tidak memecah format.
     */
    public function testCommandCollapsesWhitespace(): void
    {
        self::assertSame(
            'C:7:DATA QUERY ATTLOG',
            (new AdmsResponseBuilder())->command(7, "DATA\nQUERY\tATTLOG"),
        );
    }

    /**
     * Memastikan ID perintah harus bilangan positif.
     */
    public function testCommandRejectsNonPositiveId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new AdmsResponseBuilder())->command(0, 'REBOOT');
    }

    /**
     * Memastikan teks perintah kosong tidak menghasilkan respons tidak valid.
     */
    public function testCommandRejectsEmptyText(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new AdmsResponseBuilder())->command(1, "  \n ");
    }
}
