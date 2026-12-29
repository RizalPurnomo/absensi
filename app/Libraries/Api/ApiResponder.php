<?php

declare(strict_types=1);

namespace App\Libraries\Api;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * Membentuk respons JSON standar untuk endpoint API eksternal.
 *
 * Layer: Library. Menyatukan envelope `data`/`meta` dan `error` agar seluruh
 * endpoint memakai kontrak yang sama tanpa mengulang pengaturan header.
 *
 * Aturan bisnis: docs/API.md bagian 1 (konvensi respons).
 */
final class ApiResponder
{
    /** Content-Type untuk seluruh respons API. */
    private const CONTENT_TYPE = 'application/json; charset=utf-8';

    /** Header keamanan yang tetap ada walau request ditolak oleh filter `before`. */
    private const NOSNIFF_HEADER = 'nosniff';

    /**
     * Membentuk respons sukses berisi `data` dan `meta` bila tersedia.
     *
     * @param array<string, mixed>|list<mixed> $data       isi utama respons
     * @param array<string, mixed>             $meta       informasi paginasi atau konteks; dikosongkan bila tidak ada
     * @param int                              $statusCode kode status HTTP (200/201)
     *
     * @return ResponseInterface respons JSON
     */
    public function success(array $data, array $meta = [], int $statusCode = 200): ResponseInterface
    {
        $payload = ['data' => $data];

        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        return $this->json($payload, $statusCode);
    }

    /**
     * Membentuk respons error berisi kode, pesan, dan detail validasi opsional.
     *
     * @param int                              $statusCode kode status HTTP
     * @param string                           $code       kode error mesin (mis. `VALIDATION_ERROR`)
     * @param string                           $message    pesan aman untuk klien
     * @param array<string, mixed>             $details    detail error per field, atau kosong
     *
     * @return ResponseInterface respons JSON
     */
    public function error(int $statusCode, string $code, string $message, array $details = []): ResponseInterface
    {
        $error = [
            'code'    => $code,
            'message' => $message,
        ];

        if ($details !== []) {
            $error['details'] = $details;
        }

        return $this->json(['error' => $error], $statusCode);
    }

    /**
     * Mengemas array menjadi respons JSON dengan UTF-8 tanpa escape Unicode.
     *
     * @param array<string, mixed> $payload    isi respons
     * @param int                  $statusCode kode status HTTP
     *
     * @return ResponseInterface respons JSON
     */
    private function json(array $payload, int $statusCode): ResponseInterface
    {
        return service('response')
            ->setStatusCode($statusCode)
            ->setContentType(self::CONTENT_TYPE)
            ->setHeader('X-Content-Type-Options', self::NOSNIFF_HEADER)
            ->setBody((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
