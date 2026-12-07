<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\Adms\AdmsProtocol;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Adms;
use Config\Services;

/**
 * Melindungi endpoint `/iclock/*` yang dipanggil langsung oleh mesin absensi.
 *
 * Filter memeriksa pembatasan IP, validitas serial number, dan rate limit per
 * serial. Endpoint ini tidak memakai login maupun CSRF karena mesin tidak
 * memilikinya; pembatasan di sini adalah pengganti kontrol akses tersebut.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.6.
 */
final class AdmsDeviceFilter implements FilterInterface
{
    /** Jendela rate limit dalam detik. */
    private const RATE_WINDOW_SECONDS = 60;

    /**
     * Memeriksa izin akses sebelum request diteruskan ke controller.
     *
     * Serial number kosong sengaja dilewatkan agar controller dapat membalas
     * HTTP 400 sesuai contoh implementasi.
     *
     * @param RequestInterface  $request   request yang sedang diproses
     * @param list<string>|null $arguments argumen filter (tidak dipakai)
     *
     * @return ResponseInterface|null respons penolakan, atau null bila diizinkan
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest) {
            return null;
        }

        $config = config(Adms::class);

        if (! $this->isIpAllowed($request->getIPAddress(), $config->allowedIps)) {
            return $this->errorResponse(403);
        }

        $serialNumber = (string) $request->getGet('SN');

        if ($serialNumber === '') {
            return null;
        }

        if (preg_match(AdmsProtocol::SERIAL_PATTERN, $serialNumber) !== 1) {
            return $this->errorResponse(403);
        }

        if ($this->isRateLimited($serialNumber, $config->rateLimitPerMinute)) {
            return $this->errorResponse(429);
        }

        return null;
    }

    /**
     * Tidak ada tindakan setelah request selesai.
     *
     * @param RequestInterface  $request   request yang sedang diproses
     * @param ResponseInterface $response  respons yang dihasilkan
     * @param list<string>|null $arguments argumen filter (tidak dipakai)
     *
     * @return ResponseInterface|null selalu null
     */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }

    /**
     * Memeriksa alamat IP terhadap daftar yang diizinkan.
     *
     * @param string $ipAddress  alamat IP peminta
     * @param string $allowedIps daftar IP dipisah koma; kosong berarti semua diizinkan
     *
     * @return bool true bila alamat IP boleh mengakses endpoint
     */
    private function isIpAllowed(string $ipAddress, string $allowedIps): bool
    {
        $allowed = array_values(array_filter(
            array_map('trim', explode(',', $allowedIps)),
            static fn (string $item): bool => $item !== '',
        ));

        if ($allowed === []) {
            return true;
        }

        return in_array('*', $allowed, true) || in_array($ipAddress, $allowed, true);
    }

    /**
     * Memeriksa batas request per menit untuk satu serial number.
     *
     * @param string $serialNumber     serial number mesin
     * @param int    $maxPerMinute     batas request per menit
     *
     * @return bool true bila request berikutnya harus ditolak
     */
    private function isRateLimited(string $serialNumber, int $maxPerMinute): bool
    {
        if ($maxPerMinute <= 0) {
            return false;
        }

        $window = intdiv(time(), self::RATE_WINDOW_SECONDS);
        $key    = 'adms_rate_' . hash('sha256', $serialNumber) . '_' . $window;
        $cache  = Services::cache();
        $count  = (int) ($cache->get($key) ?? 0) + 1;

        $cache->save($key, $count, self::RATE_WINDOW_SECONDS);

        return $count > $maxPerMinute;
    }

    /**
     * Membuat respons penolakan teks polos tanpa detail internal.
     *
     * @param int $statusCode kode status HTTP
     *
     * @return ResponseInterface respons `ERROR` dengan Content-Type teks polos
     */
    private function errorResponse(int $statusCode): ResponseInterface
    {
        return service('response')
            ->setStatusCode($statusCode)
            ->setContentType(AdmsProtocol::CONTENT_TYPE)
            ->setBody(AdmsProtocol::ERROR);
    }
}
