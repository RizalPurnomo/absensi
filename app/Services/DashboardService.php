<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Dashboard\DashboardSummary;
use App\Domain\Device\DevicePresence;
use App\Repositories\CalculationQueueRepository;
use App\Repositories\DashboardRepository;
use App\Repositories\PinMappingRepository;
use DateTimeImmutable;

/**
 * Use-case penyusunan kartu dashboard.
 *
 * Layer: Service. Menggabungkan hitungan device, PIN belum terdaftar, antrian
 * kalkulasi, dan kehadiran hari ini menjadi satu `DashboardSummary`. Waktu
 * acuan diinjeksikan agar hasil dapat diuji tanpa bergantung jam sistem.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.2 dan 7.3, serta
 * docs/PRD.md FR-DEV-3.
 */
final class DashboardService
{
    /**
     * @param DashboardRepository        $repository  agregasi device dan kehadiran
     * @param PinMappingRepository       $pinMapping  hitungan PIN belum terpetakan
     * @param CalculationQueueRepository $queue       hitungan antrian kalkulasi
     * @param DevicePresence             $presence    ambang waktu online device
     */
    public function __construct(
        private readonly DashboardRepository $repository,
        private readonly PinMappingRepository $pinMapping,
        private readonly CalculationQueueRepository $queue,
        private readonly DevicePresence $presence,
    ) {
    }

    /**
     * Menyusun seluruh angka kartu dashboard.
     *
     * Kehadiran memakai tanggal `now` pada zona aplikasi. Bila `departmentId`
     * diisi, hitungan kehadiran dibatasi ke departemen tersebut (supervisor);
     * angka device, PIN, dan antrian selalu global karena tidak memiliki
     * departemen.
     *
     * @param DateTimeImmutable $now          waktu acuan dashboard (zona aplikasi)
     * @param int|null          $departmentId ID departemen untuk kehadiran, null untuk semua
     *
     * @return DashboardSummary ringkasan siap ditampilkan
     *
     * Contoh: supervisor departemen 1 hanya menerima hitungan kehadiran
     * pegawai departemen 1, sedangkan jumlah antrian tetap seluruh antrian.
     */
    public function summary(DateTimeImmutable $now, ?int $departmentId = null): DashboardSummary
    {
        $devices    = $this->repository->countDevicePresence($this->presence->onlineSince($now));
        $attendance = $this->repository->countTodayAttendance($now->format('Y-m-d'), $departmentId);

        return new DashboardSummary(
            date: $now,
            devicesOnline: $devices['online'],
            devicesOffline: $devices['offline'],
            unmappedPins: $this->pinMapping->countUnmappedPins(''),
            queuePending: $this->queue->countAll(),
            presentToday: $attendance['present'],
            lateToday: $attendance['late'],
            absentToday: $attendance['absent'],
            pendingToday: $attendance['pending'],
        );
    }
}
