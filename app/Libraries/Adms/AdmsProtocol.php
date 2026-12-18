<?php

declare(strict_types=1);

namespace App\Libraries\Adms;

/**
 * Konstanta bersama protokol ADMS.
 *
 * Layer: Library (PHP murni). Konstanta dipakai oleh controller, filter, dan
 * service agar batas keamanan serta teks balasan tidak tersebar di banyak file.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.2-§5.6.
 */
final class AdmsProtocol
{
    /** Balasan sukses yang dikenali mesin. */
    public const OK = 'OK';

    /** Balasan gagal generik tanpa detail internal. */
    public const ERROR = 'ERROR';

    /** Content-Type seluruh endpoint ADMS. */
    public const CONTENT_TYPE = 'text/plain';

    /** Pola serial number mesin yang diterima. */
    public const SERIAL_PATTERN = '/^[A-Za-z0-9_-]{1,50}$/';

    /** Nama tabel ATTLOG pada parameter `table`. */
    public const ATTLOG_TABLE = 'ATTLOG';

    /** Nama tabel USERINFO (daftar pegawai mesin) pada parameter `table`. */
    public const USERINFO_TABLE = 'USERINFO';

    /** Nama tabel OPERLOG yang pada beberapa firmware membawa baris `USER ...`. */
    public const OPERLOG_TABLE = 'OPERLOG';

    /** Batas ukuran body request ADMS, dalam byte (2 MB). */
    public const MAX_BODY_BYTES = 2_097_152;
}
