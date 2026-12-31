<?php

declare(strict_types=1);

namespace App\Domain\Api;

/**
 * Satu halaman hasil endpoint baca API beserta metadata paginasinya.
 *
 * Layer: Domain. Menyatukan `data` dan `meta` agar seluruh endpoint baca
 * menghasilkan envelope yang sama (docs/API.md bagian 1).
 */
final readonly class ApiPageResult
{
    /**
     * @param list<array<string, mixed>> $data    baris hasil pada halaman ini
     * @param int                        $page    nomor halaman yang diminta (mulai 1)
     * @param int                        $perPage jumlah baris maksimum per halaman
     * @param int                        $total   jumlah seluruh baris yang cocok
     */
    public function __construct(
        public array $data,
        public int $page,
        public int $perPage,
        public int $total,
    ) {
    }

    /**
     * Menyusun metadata paginasi standar API.
     *
     * @return array{page: int, per_page: int, total: int, total_pages: int} metadata paginasi
     */
    public function meta(): array
    {
        return [
            'page'        => $this->page,
            'per_page'    => $this->perPage,
            'total'       => $this->total,
            'total_pages' => max(1, (int) ceil($this->total / $this->perPage)),
        ];
    }
}
