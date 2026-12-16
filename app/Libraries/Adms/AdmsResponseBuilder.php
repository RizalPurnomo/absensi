<?php

declare(strict_types=1);

namespace App\Libraries\Adms;

use InvalidArgumentException;

/**
 * Menyusun teks respons protokol ADMS untuk mesin absensi.
 *
 * Layer: Library (PHP murni, tanpa database). Seluruh respons memakai teks
 * polos dan diakhiri baris CRLF agar sesuai kebiasaan firmware ZKTeco. Nilai
 * dari luar (serial, stamp, teks perintah) divalidasi atau dinetralkan supaya
 * tidak bisa menyuntikkan baris baru ke respons perangkat.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.3.
 */
final class AdmsResponseBuilder
{
    /** Balasan sukses generik. */
    private const OK = 'OK';

    /** Balasan kegagalan generik tanpa detail internal. */
    private const ERROR = 'ERROR';

    /** Penanda stamp kosong pada handshake. */
    private const NONE = 'None';

    /** Pemisah baris respons perangkat. */
    private const LINE_ENDING = "\r\n";

    /** Serial number yang boleh muncul di respons. */
    private const SERIAL_PATTERN = '/^[A-Za-z0-9_-]{1,50}$/';

    /** Karakter stamp yang aman untuk respons perangkat. */
    private const STAMP_PATTERN = '/^[A-Za-z0-9_.:-]{1,50}$/';

    /** Offset zona waktu paling barat yang diakui. */
    private const MIN_TIMEZONE_OFFSET = -12;

    /** Offset zona waktu paling timur yang diakui. */
    private const MAX_TIMEZONE_OFFSET = 14;

    /** Interval polling `getrequest` dalam detik. */
    private const DELAY_SECONDS = 30;

    /** Jeda sebelum mesin mencoba ulang saat terjadi error, dalam detik. */
    private const ERROR_DELAY_SECONDS = 60;

    /**
     * Membuat balasan sukses generik.
     *
     * @return string teks `OK`
     */
    public function ok(): string
    {
        return self::OK;
    }

    /**
     * Membuat balasan gagal generik.
     *
     * Tidak pernah memuat detail internal agar stack trace tidak bocor ke mesin.
     *
     * @return string teks `ERROR`
     */
    public function error(): string
    {
        return self::ERROR;
    }

    /**
     * Menyusun konfigurasi handshake untuk mesin yang sudah terdaftar.
     *
     * @param string      $serialNumber        serial number mesin yang sudah tervalidasi
     * @param string|null $attlogStamp         nilai `devices.last_attlog_stamp`, atau null
     * @param string|null $operlogStamp        nilai `devices.last_operlog_stamp`, atau null
     * @param int         $timezoneOffsetHours offset zona mesin dalam jam, misalnya 7 untuk WIB
     *
     * @return string konfigurasi multi-baris siap dikirim sebagai `text/plain`
     *
     * @throws InvalidArgumentException bila serial atau offset zona waktu tidak valid
     *
     * Contoh: serial "TEST001", stamp null, offset 7 => ATTLOGStamp=None dan TimeZone=7.
     */
    public function handshake(
        string $serialNumber,
        ?string $attlogStamp,
        ?string $operlogStamp,
        int $timezoneOffsetHours,
    ): string {
        $this->assertSerialNumber($serialNumber);
        $this->assertTimezoneOffset($timezoneOffsetHours);

        $lines = [
            'GET OPTION FROM: ' . $serialNumber,
            'ATTLOGStamp=' . $this->stampValue($attlogStamp),
            'OPERLOGStamp=' . $this->stampValue($operlogStamp),
            'ATTPHOTOStamp=' . self::NONE,
            'ErrorDelay=' . self::ERROR_DELAY_SECONDS,
            'Delay=' . self::DELAY_SECONDS,
            'TransInterval=1',
            'TransFlag=TransData AttLog OpLog',
            'TimeZone=' . $timezoneOffsetHours,
            'Realtime=1',
            'Encrypt=None',
        ];

        return implode(self::LINE_ENDING, $lines);
    }

    /**
     * Menyusun perintah untuk dikirim saat mesin melakukan polling.
     *
     * Karakter CR/LF dibuang agar tidak memecah format `C:<id>:<perintah>`
     * yang diharapkan firmware. TAB dipertahankan karena dipakai sebagai
     * pemisah kolom pada perintah `DATA UPDATE USERINFO`.
     *
     * @param int    $id          ID baris `device_commands`
     * @param string $commandText teks perintah dari database, misalnya `REBOOT`
     *
     * @return string perintah berformat `C:<id>:<perintah>`
     *
     * @throws InvalidArgumentException bila ID tidak positif atau teks perintah kosong
     *
     * Contoh: command(101, 'REBOOT') => "C:101:REBOOT".
     */
    public function command(int $id, string $commandText): string
    {
        if ($id <= 0) {
            throw new InvalidArgumentException('ID perintah harus bilangan positif.');
        }

        $normalized = str_replace(["\r", "\n"], '', $commandText);

        if (trim($normalized) === '') {
            throw new InvalidArgumentException('Teks perintah tidak boleh kosong.');
        }

        return sprintf('C:%d:%s', $id, $normalized);
    }

    /**
     * Menormalkan nilai stamp agar aman dipakai di respons.
     *
     * Stamp berasal dari request mesin dan disimpan di database; bila kosong
     * atau mengandung karakter di luar daftar aman, nilainya diganti `None`.
     *
     * @param string|null $stamp nilai stamp dari database
     *
     * @return string stamp aman atau `None`
     */
    private function stampValue(?string $stamp): string
    {
        $trimmed = trim((string) $stamp);

        if ($trimmed === '') {
            return self::NONE;
        }

        return preg_match(self::STAMP_PATTERN, $trimmed) === 1 ? $trimmed : self::NONE;
    }

    /**
     * Memastikan serial number aman untuk ditulis ke respons.
     *
     * @param string $serialNumber serial number dari request
     *
     * @throws InvalidArgumentException bila serial tidak sesuai pola
     */
    private function assertSerialNumber(string $serialNumber): void
    {
        if (preg_match(self::SERIAL_PATTERN, $serialNumber) !== 1) {
            throw new InvalidArgumentException('Serial number tidak valid.');
        }
    }

    /**
     * Memastikan offset zona waktu berada pada rentang yang masuk akal.
     *
     * @param int $timezoneOffsetHours offset zona dalam jam
     *
     * @throws InvalidArgumentException bila offset di luar rentang -12 sampai 14
     */
    private function assertTimezoneOffset(int $timezoneOffsetHours): void
    {
        if ($timezoneOffsetHours < self::MIN_TIMEZONE_OFFSET || $timezoneOffsetHours > self::MAX_TIMEZONE_OFFSET) {
            throw new InvalidArgumentException('Offset zona waktu tidak valid.');
        }
    }
}
