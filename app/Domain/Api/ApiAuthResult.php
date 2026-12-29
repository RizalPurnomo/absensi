<?php

declare(strict_types=1);

namespace App\Domain\Api;

/**
 * Hasil autentikasi satu request API eksternal.
 *
 * Layer: Domain. Value object tanpa dependensi CodeIgniter agar hasil
 * autentikasi dapat diuji dan dibaca controller/filter secara eksplisit.
 *
 * Aturan bisnis: docs/API.md bagian 1 (autentikasi dan scope).
 */
final readonly class ApiAuthResult
{
    /**
     * @param bool                 $isAuthenticated true bila token, IP, scope, dan rate limit lolos
     * @param array<string, mixed>|null $client      baris klien yang terautentikasi, atau null
     * @param int                  $statusCode      kode status HTTP (200 bila berhasil)
     * @param string|null          $errorCode       kode error mesin, atau null bila berhasil
     * @param string|null          $message         pesan error untuk klien, atau null bila berhasil
     */
    private function __construct(
        public bool $isAuthenticated,
        public ?array $client,
        public int $statusCode,
        public ?string $errorCode,
        public ?string $message,
    ) {
    }

    /**
     * Membentuk hasil autentikasi yang berhasil.
     *
     * @param array<string, mixed> $client baris klien aktif dari `api_clients`
     *
     * @return self hasil sukses dengan status 200
     */
    public static function success(array $client): self
    {
        return new self(true, $client, 200, null, null);
    }

    /**
     * Membentuk hasil autentikasi yang ditolak.
     *
     * @param int    $statusCode kode status HTTP (401, 403, atau 429)
     * @param string $errorCode  kode error yang terdokumentasi di docs/API.md
     * @param string $message    pesan error aman tanpa detail internal
     *
     * @return self hasil gagal tanpa data klien
     */
    public static function failure(int $statusCode, string $errorCode, string $message): self
    {
        return new self(false, null, $statusCode, $errorCode, $message);
    }
}
