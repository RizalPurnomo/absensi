<?php

declare(strict_types=1);

namespace App\Libraries\Adms;

use DateTimeImmutable;

/**
 * Satu tap hasil parsing baris ATTLOG.
 *
 * Layer: Library (PHP murni, tanpa database). PIN dan waktu sudah divalidasi
 * ketat oleh parser; kolom opsional disimpan apa adanya agar bisa ditelusuri.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.4.
 */
final readonly class AttlogRecord
{
    /**
     * Membuat record tap hasil parsing.
     *
     * @param string            $pin        PIN mesin yang sudah lolos validasi
     * @param DateTimeImmutable $punchTime  waktu tap lokal mesin tanpa konversi zona
     * @param int|null          $statusCode nilai kolom Status bila berupa angka
     * @param int|null          $verifyType nilai kolom Verify bila berupa angka
     * @param string|null       $workCode   nilai kolom WorkCode bila tidak kosong
     * @param string            $rawLine    baris asli yang sudah dipangkas
     */
    public function __construct(
        public string $pin,
        public DateTimeImmutable $punchTime,
        public ?int $statusCode,
        public ?int $verifyType,
        public ?string $workCode,
        public string $rawLine,
    ) {
    }
}
