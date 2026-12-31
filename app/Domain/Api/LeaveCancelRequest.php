<?php

declare(strict_types=1);

namespace App\Domain\Api;

/**
 * Permintaan pembatalan cuti dari aplikasi ecuti yang sudah divalidasi (T-045).
 *
 * Layer: Domain. Memusatkan validasi `POST /api/v1/leaves/cancel` agar controller
 * tidak berisi aturan masukan.
 *
 * Aturan bisnis: docs/API.md bagian 4.2.
 */
final readonly class LeaveCancelRequest
{
    /** Panjang maksimum `external_id` mengikuti kolom `employee_exceptions.external_id`. */
    private const MAX_EXTERNAL_ID_LENGTH = 64;

    /**
     * @param string $externalId ID unik pengajuan di ecuti yang akan dibatalkan
     */
    public function __construct(public string $externalId)
    {
    }

    /**
     * Memvalidasi isi body `POST /api/v1/leaves/cancel`.
     *
     * @param array<string, mixed> $raw body JSON mentah
     *
     * @return self permintaan yang sudah dinormalkan
     *
     * @throws ApiValidationException bila `external_id` tidak sah
     */
    public static function fromArray(array $raw): self
    {
        $value = $raw['external_id'] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new ApiValidationException(['external_id' => 'Wajib diisi.']);
        }

        $externalId = trim($value);

        if (mb_strlen($externalId) > self::MAX_EXTERNAL_ID_LENGTH) {
            throw new ApiValidationException(['external_id' => 'Maksimal ' . self::MAX_EXTERNAL_ID_LENGTH . ' karakter.']);
        }

        return new self($externalId);
    }
}
