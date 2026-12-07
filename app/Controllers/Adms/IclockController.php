<?php

declare(strict_types=1);

namespace App\Controllers\Adms;

use App\Controllers\BaseController;
use App\Libraries\Adms\AdmsProtocol;
use CodeIgniter\HTTP\ResponseInterface;
use Config\App;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Endpoint ADMS `/iclock/*` yang dipanggil langsung oleh mesin absensi.
 *
 * Layer: Controller. Hanya membaca parameter request dan meneruskannya ke
 * `AdmsService`; seluruh logika protokol berada di service. Semua respons
 * berupa teks polos dan tidak pernah memuat stack trace.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.2-§5.6.
 */
final class IclockController extends BaseController
{
    /**
     * GET = handshake awal mesin; POST = pengiriman data (ATTLOG dan lainnya).
     *
     * @return ResponseInterface konfigurasi handshake atau `OK`
     */
    public function cdata(): ResponseInterface
    {
        $serialNumber = (string) $this->request->getGet('SN');

        if ($serialNumber === '') {
            return $this->plain(AdmsProtocol::ERROR, 400);
        }

        $service = Services::admsService();

        try {
            if ($this->request->is('get')) {
                $result = $service->handleHandshake(
                    $serialNumber,
                    $this->request->getIPAddress(),
                    (string) $this->request->getGet('pushver'),
                    $this->queryString(),
                    $this->now(),
                );

                return $this->plain($result->body, $result->statusCode);
            }

            $body = (string) $this->request->getBody();

            if (strlen($body) > AdmsProtocol::MAX_BODY_BYTES) {
                return $this->plain(AdmsProtocol::ERROR, 413);
            }

            $result = $service->handlePush(
                $serialNumber,
                (string) $this->request->getGet('table'),
                (string) $this->request->getGet('Stamp'),
                $body,
                $this->queryString(),
                $this->now(),
            );

            return $this->plain($result->body, $result->statusCode);
        } catch (Throwable $exception) {
            return $this->failure('cdata', $exception);
        }
    }

    /**
     * Polling berkala mesin: heartbeat sekaligus pengambilan perintah tertunda.
     *
     * @return ResponseInterface perintah `C:<id>:<teks>` atau `OK`
     */
    public function getRequest(): ResponseInterface
    {
        try {
            $result = Services::admsService()->handlePoll(
                (string) $this->request->getGet('SN'),
                $this->queryString(),
                $this->now(),
            );

            return $this->plain($result->body, $result->statusCode);
        } catch (Throwable $exception) {
            return $this->failure('getrequest', $exception);
        }
    }

    /**
     * Laporan hasil eksekusi perintah dari mesin.
     *
     * @return ResponseInterface selalu `OK` bila device dikenal
     */
    public function deviceCmd(): ResponseInterface
    {
        try {
            $result = Services::admsService()->handleCommandResult(
                (string) $this->request->getGet('SN'),
                (string) $this->request->getBody(),
                $this->queryString(),
                $this->now(),
            );

            return $this->plain($result->body, $result->statusCode);
        } catch (Throwable $exception) {
            return $this->failure('devicecmd', $exception);
        }
    }

    /**
     * Menyusun respons teks polos dengan kode status tertentu.
     *
     * @param string $body       isi respons, misalnya `OK`
     * @param int    $statusCode kode status HTTP
     *
     * @return ResponseInterface respons teks polos
     */
    private function plain(string $body, int $statusCode = 200): ResponseInterface
    {
        return $this->response
            ->setStatusCode($statusCode)
            ->setContentType(AdmsProtocol::CONTENT_TYPE)
            ->setBody($body);
    }

    /**
     * Mencatat error tak terduga ke log server dan membalas `ERROR` 500.
     *
     * Detail hanya ditulis ke log agar tidak bocor ke mesin.
     *
     * @param string    $endpoint  nama endpoint untuk pesan log
     * @param Throwable $exception kesalahan yang terjadi
     *
     * @return ResponseInterface respons `ERROR` 500
     */
    private function failure(string $endpoint, Throwable $exception): ResponseInterface
    {
        log_message('error', 'ADMS {endpoint} gagal: {message}', [
            'endpoint' => $endpoint,
            'message'  => $exception->getMessage(),
        ]);

        return $this->plain(AdmsProtocol::ERROR, 500);
    }

    /**
     * Mengambil query string mentah untuk dicatat pada `adms_request_logs`.
     *
     * @return string query string tanpa tanda tanya
     */
    private function queryString(): string
    {
        return $this->request->getUri()->getQuery();
    }

    /**
     * Membuat waktu sekarang pada zona waktu aplikasi.
     *
     * @return DateTimeImmutable waktu aplikasi (`Asia/Jakarta`)
     */
    private function now(): DateTimeImmutable
    {
        $app = config(App::class);

        return new DateTimeImmutable('now', new DateTimeZone($app->appTimezone));
    }
}
