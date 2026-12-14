<?php

declare(strict_types=1);

namespace App\Domain\Device;

/**
 * Hasil percobaan memasukkan perintah ke antrian mesin.
 *
 * Layer: Domain (PHP murni). Controller memakai nilai ini untuk memilih pesan
 * flash tanpa perlu mengetahui aturan status device.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.3 dan docs/UI_REPORTS.md §7.3.
 */
enum CommandQueueResult
{
    /** Perintah berhasil disimpan dengan status `pending`. */
    case Queued;

    /** ID device tidak ditemukan. */
    case DeviceNotFound;

    /** Device belum aktif sehingga perintah tidak akan pernah diambil. */
    case DeviceNotActive;

    /** Perintah yang sama masih menunggu dikirim/diakui sehingga tidak ditumpuk. */
    case AlreadyQueued;

    /** Rentang tanggal tarik log tidak valid. */
    case InvalidDateRange;
}
