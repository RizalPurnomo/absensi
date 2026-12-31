<?php

declare(strict_types=1);

namespace App\Domain\Api;

use RuntimeException;

/**
 * Menandakan sumber daya yang dirujuk klien API tidak ditemukan.
 *
 * Layer: Domain. Dipakai untuk menerjemahkan kondisi tidak ditemukan menjadi
 * respons 404 `NOT_FOUND` tanpa menyimpan aturan HTTP di controller.
 *
 * Aturan bisnis: docs/API.md bagian 1 (konvensi error) dan bagian 4.2.
 */
final class ApiNotFoundException extends RuntimeException
{
    /**
     * @param string $message pesan aman untuk klien
     */
    public function __construct(string $message = 'Sumber daya tidak ditemukan.')
    {
        parent::__construct($message);
    }
}
