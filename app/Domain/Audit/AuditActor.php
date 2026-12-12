<?php

declare(strict_types=1);

namespace App\Domain\Audit;

/**
 * Identitas pelaku perubahan yang dicatat pada jejak audit.
 *
 * Layer: Domain. Nilai ini dibentuk controller dari sesi dan alamat IP request
 * lalu diteruskan ke service, sehingga service tetap dapat diuji tanpa HTTP.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §5.
 */
final readonly class AuditActor
{
    /**
     * @param int|null    $userId    ID pengguna pelaku, atau null untuk proses sistem
     * @param string|null $ipAddress alamat IP pelaku, atau null bila tidak tersedia
     */
    public function __construct(
        public ?int $userId = null,
        public ?string $ipAddress = null,
    ) {
    }

    /**
     * Membuat pelaku untuk proses otomatis tanpa pengguna.
     *
     * @return self pelaku dengan `userId` dan `ipAddress` bernilai null
     */
    public static function system(): self
    {
        return new self();
    }
}
