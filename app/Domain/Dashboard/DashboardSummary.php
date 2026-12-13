<?php

declare(strict_types=1);

namespace App\Domain\Dashboard;

use DateTimeImmutable;

/**
 * Ringkasan angka yang ditampilkan pada kartu dashboard.
 *
 * Layer: Domain. Objek baca-saja ini hanya membawa angka hasil query agar
 * controller dan view tidak perlu mengetahui cara menghitungnya. Seluruh
 * angka sudah difilter sesuai departemen pengguna sebelum dibentuk.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.3.
 */
final readonly class DashboardSummary
{
    /**
     * @param DateTimeImmutable $date         waktu acuan dashboard (zona aplikasi)
     * @param int               $devicesOnline jumlah device yang terlihat dalam lima menit terakhir
     * @param int               $devicesOffline jumlah device yang tidak memenuhi ambang online
     * @param int               $unmappedPins jumlah PIN berbeda yang belum terpetakan
     * @param int               $queuePending jumlah pasangan tertunda pada `calculation_queue`
     * @param int               $presentToday jumlah baris `HADIR` hari ini
     * @param int               $lateToday    jumlah baris hari ini dengan `late_minutes > 0`
     * @param int               $absentToday  jumlah baris `ALPHA` hari ini
     * @param int               $pendingToday jumlah baris `PENDING` hari ini
     */
    public function __construct(
        public DateTimeImmutable $date,
        public int $devicesOnline,
        public int $devicesOffline,
        public int $unmappedPins,
        public int $queuePending,
        public int $presentToday,
        public int $lateToday,
        public int $absentToday,
        public int $pendingToday,
    ) {
    }
}
