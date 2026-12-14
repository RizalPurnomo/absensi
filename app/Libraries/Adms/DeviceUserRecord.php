<?php

declare(strict_types=1);

namespace App\Libraries\Adms;

/**
 * Satu pengguna mesin hasil parsing baris USERINFO.
 *
 * Layer: Library (PHP murni, tanpa database). Hanya PIN, nama, dan privilege
 * yang dibawa keluar parser. Password dan card sengaja dibuang agar tidak
 * pernah tersimpan atau tercatat di log aplikasi.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.4.
 */
final readonly class DeviceUserRecord
{
    /**
     * Membuat record pengguna mesin hasil parsing.
     *
     * @param string      $pin       PIN mesin yang sudah lolos validasi
     * @param string|null $name      nama yang tersimpan di mesin, atau null bila kosong
     * @param int|null    $privilege nilai kolom Pri bila berupa angka
     */
    public function __construct(
        public string $pin,
        public ?string $name,
        public ?int $privilege,
    ) {
    }
}
