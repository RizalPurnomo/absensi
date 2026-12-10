<?php

declare(strict_types=1);

namespace App\Domain\Employee;

/**
 * Ringkasan hasil impor CSV pegawai.
 *
 * Layer: Domain. Baris yang tidak valid dikumpulkan tanpa menggagalkan baris
 * lain, sesuai acceptance T-010. Setiap error menyebut nomor baris asli pada
 * berkas agar mudah diperbaiki.
 */
final readonly class EmployeeImportResult
{
    /**
     * @param int                                                            $imported jumlah baris yang berhasil disimpan
     * @param int                                                            $skipped  jumlah baris yang dilewati
     * @param list<array{line: int, identifier: string, message: string}>    $errors   rincian baris yang dilewati
     */
    public function __construct(
        public int $imported,
        public int $skipped,
        public array $errors,
    ) {
    }
}
