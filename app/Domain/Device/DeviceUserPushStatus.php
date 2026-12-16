<?php

declare(strict_types=1);

namespace App\Domain\Device;

/**
 * Status pengiriman nama pegawai ke mesin pada tabel `device_users`.
 *
 * Layer: Domain (PHP murni, tanpa dependensi CI4). Status dipakai untuk
 * menampilkan hasil sinkronisasi dan dicatat saat mesin mengirim `devicecmd`.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.3 dan §5.5.1.
 */
enum DeviceUserPushStatus: string
{
    /** Belum pernah ada perintah update nama untuk baris ini. */
    case None = 'none';

    /** Perintah sudah diantrikan dan belum diakui mesin. */
    case Queued = 'queued';

    /** Mesin mengakui perintah dengan `Return=0`. */
    case Done = 'done';

    /** Mesin mengakui perintah dengan kode selain nol. */
    case Failed = 'failed';

    /**
     * Mengambil label status untuk tampilan bahasa Indonesia.
     *
     * @return string label singkat, misalnya `Terkirim`
     */
    public function label(): string
    {
        return match ($this) {
            self::None   => 'Belum dikirim',
            self::Queued => 'Terkirim',
            self::Done   => 'Berhasil',
            self::Failed => 'Gagal',
        };
    }
}
