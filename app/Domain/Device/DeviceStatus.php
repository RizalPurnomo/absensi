<?php

declare(strict_types=1);

namespace App\Domain\Device;

/**
 * Status siklus hidup mesin absensi pada tabel `devices`.
 *
 * Layer: Domain (PHP murni, tanpa dependensi CI4). Status menentukan apakah
 * data mesin boleh memicu kalkulasi dan apakah perintah boleh diantrikan.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.5 dan docs/UI_REPORTS.md §7.3.
 */
enum DeviceStatus: string
{
    /** Mesin baru terdaftar dan menunggu persetujuan admin. */
    case Pending = 'pending';

    /** Mesin aktif; log yang masuk memicu antrian kalkulasi. */
    case Active = 'active';

    /** Mesin dinonaktifkan; data yang dikirim tidak disimpan. */
    case Disabled = 'disabled';

    /**
     * Mengambil label status untuk tampilan bahasa Indonesia.
     *
     * @return string label singkat, misalnya `Aktif`
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending  => 'Menunggu',
            self::Active   => 'Aktif',
            self::Disabled => 'Nonaktif',
        };
    }
}
