<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Domain\Api\ApiPageResult;
use App\Domain\Api\ApiValidationException;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

/**
 * Endpoint baca data master dan laporan untuk aplikasi kepegawaian (T-044).
 *
 * Layer: Controller. Seluruh validasi dan pengambilan data didelegasikan ke
 * `ApiReadService`; controller hanya memeriksa metode HTTP dan membungkus hasil
 * atau error ke envelope JSON standar.
 *
 * Aturan bisnis: docs/API.md bagian 2–3.
 */
final class ReadController extends BaseApiController
{
    /**
     * Mengembalikan satu halaman master pegawai.
     *
     * @return ResponseInterface respons JSON berisi `data` dan `meta`
     */
    public function employees(): ResponseInterface
    {
        return $this->handle(fn (): ApiPageResult => Services::apiReadService()->employees($this->queryParams()));
    }

    /**
     * Mengembalikan satu halaman Attendance Report.
     *
     * @return ResponseInterface respons JSON berisi `data` dan `meta`
     */
    public function attendanceReport(): ResponseInterface
    {
        return $this->handle(fn (): ApiPageResult => Services::apiReadService()->attendanceReport($this->queryParams()));
    }

    /**
     * Mengembalikan satu halaman log tap mentah (Raw Data).
     *
     * @return ResponseInterface respons JSON berisi `data` dan `meta`
     */
    public function rawData(): ResponseInterface
    {
        return $this->handle(fn (): ApiPageResult => Services::apiReadService()->rawData($this->queryParams()));
    }

    /**
     * Mengambil seluruh parameter query GET sebagai array asosiatif.
     *
     * @return array<string, mixed> parameter query, atau kosong bila tidak ada
     */
    private function queryParams(): array
    {
        $params = $this->request->getGet();

        return is_array($params) ? $params : [];
    }

    /**
     * Menjalankan satu handler baca dengan pengecekan metode dan konversi error validasi.
     *
     * @param callable(): ApiPageResult $read handler pengambilan data dari service
     *
     * @return ResponseInterface respons JSON sukses, 405, atau 422
     */
    private function handle(callable $read): ResponseInterface
    {
        if (strtoupper($this->request->getMethod()) !== 'GET') {
            return $this->responder()->error(405, 'METHOD_NOT_ALLOWED', 'Metode HTTP tidak didukung untuk endpoint ini.');
        }

        try {
            $result = $read();
        } catch (ApiValidationException $exception) {
            return $this->responder()->error(422, 'VALIDATION_ERROR', $exception->getMessage(), $exception->details);
        }

        return $this->responder()->success($result->data, $result->meta());
    }
}
