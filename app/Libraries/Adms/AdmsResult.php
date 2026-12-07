<?php

declare(strict_types=1);

namespace App\Libraries\Adms;

/**
 * Hasil pemrosesan satu request ADMS: teks balasan dan kode HTTP.
 *
 * Layer: Library (PHP murni). Controller hanya meneruskan kedua nilai ini ke
 * respons HTTP, sehingga service tetap bebas dari kelas CodeIgniter.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.3 dan §5.6.
 */
final readonly class AdmsResult
{
    /**
     * Membuat hasil pemrosesan request ADMS.
     *
     * @param string $body       teks balasan untuk mesin
     * @param int    $statusCode kode status HTTP yang harus dikirim
     */
    public function __construct(
        public string $body,
        public int $statusCode = 200,
    ) {
    }

    /**
     * Membuat hasil sukses dengan teks balasan tertentu.
     *
     * @param string $body teks balasan, biasanya `OK` atau konfigurasi handshake
     *
     * @return self hasil dengan status HTTP 200
     */
    public static function ok(string $body = AdmsProtocol::OK): self
    {
        return new self($body);
    }

    /**
     * Membuat hasil gagal dengan teks `ERROR` dan status HTTP tertentu.
     *
     * @param int $statusCode kode status HTTP, misalnya 403 atau 413
     *
     * @return self hasil gagal tanpa detail internal
     */
    public static function error(int $statusCode): self
    {
        return new self(AdmsProtocol::ERROR, $statusCode);
    }
}
