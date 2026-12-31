<?php

declare(strict_types=1);

namespace App\Domain\Api;

use RuntimeException;

/**
 * Menandakan parameter request API tidak sah beserta detail per field.
 *
 * Layer: Domain. Detail field dipakai `BaseApiController` untuk menyusun
 * respons 422 `VALIDATION_ERROR` tanpa menyimpan aturan validasi di controller.
 *
 * Aturan bisnis: docs/API.md bagian 1 (konvensi error).
 */
final class ApiValidationException extends RuntimeException
{
    /**
     * @param array<string, string> $details pesan error indeks per nama field
     */
    public function __construct(public readonly array $details)
    {
        parent::__construct('Parameter tidak sah.');
    }
}
