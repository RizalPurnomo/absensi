<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\CalculationQueueRepository;
use DateTimeImmutable;

/**
 * Mengelola antrian kalkulasi kehadiran.
 *
 * Layer: Service. Saat ini hanya menyediakan operasi `enqueue`; worker
 * `attendance:calculate` ditambahkan pada task T-020. Semua pemanggil cukup
 * memakai service ini agar penulisan antrian tetap terpusat dan idempoten.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §5 dan docs/ARCHITECTURE.md §3.4.
 */
final class CalculationService
{
    /** Alasan antrian saat pasangan berasal dari log tap mesin. */
    public const REASON_RAW_LOG = 'raw_log';

    /** Alasan antrian saat device yang semula nonaktif diaktifkan admin. */
    public const REASON_DEVICE_ACTIVATION = 'device_activation';

    /** Alasan antrian saat PIN mesin dihubungkan ke pegawai. */
    public const REASON_PIN_MAPPING = 'pin_mapping';

    /** Alasan antrian saat kalender libur berubah. */
    public const REASON_HOLIDAY = 'holiday';

    /** Alasan antrian saat konfigurasi shift berubah. */
    public const REASON_SHIFT = 'shift';

    /** Alasan antrian saat status exception pegawai berubah. */
    public const REASON_EXCEPTION = 'exception';

    /** Alasan antrian saat jadwal pegawai dibuat, diubah, atau dihapus. */
    public const REASON_SCHEDULE = 'schedule';

    /**
     * @param CalculationQueueRepository $queue akses data antrian kalkulasi
     */
    public function __construct(private readonly CalculationQueueRepository $queue)
    {
    }

    /**
     * Menambahkan beberapa pasangan pegawai-tanggal ke antrian.
     *
     * Pasangan yang sama dalam satu panggilan dideduplikasi terlebih dahulu;
     * duplikat dengan antrian yang sudah ada diabaikan oleh unique key.
     *
     * @param list<array{employee_id: int, work_date: string}> $pairs pasangan yang akan diantrikan
     * @param string                                           $reason alasan singkat perubahan
     * @param DateTimeImmutable                                $now    waktu penambahan
     *
     * Contoh: dua tap pegawai 5 pada 2026-11-04 hanya menghasilkan satu baris.
     */
    public function enqueueMany(array $pairs, string $reason, DateTimeImmutable $now): void
    {
        if ($pairs === []) {
            return;
        }

        $unique = [];

        foreach ($pairs as $pair) {
            $unique[$pair['employee_id'] . '|' . $pair['work_date']] = $pair;
        }

        $this->queue->enqueue(array_values($unique), $reason, $now);
    }
}
