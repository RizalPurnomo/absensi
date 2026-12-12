<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\DeviceRepository;
use App\Repositories\RawLogRepository;
use DateTimeImmutable;

/**
 * Menyediakan data laporan Raw Data: filter tanggal, mesin, dan PIN dengan
 * paginasi sisi server.
 *
 * Layer: Service. Laporan ini sengaja tidak menerapkan aturan kehadiran apa
 * pun; service hanya menormalkan filter, membatasi halaman, dan mengambil
 * data mentah dari repository.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.4 (Raw Data tanpa aturan bisnis).
 */
final class RawReportService
{
    /** Format tanggal filter dan database. */
    public const DATE_FORMAT = 'Y-m-d';

    /**
     * @param RawLogRepository $logs    data tap mentah beserta mesin dan pegawai
     * @param DeviceRepository $devices pilihan mesin pada form filter
     */
    public function __construct(
        private readonly RawLogRepository $logs,
        private readonly DeviceRepository $devices,
    ) {
    }

    /**
     * Mengambil satu halaman laporan Raw Data.
     *
     * Tanggal kosong atau tidak valid diganti tanggal hari ini agar halaman
     * pertama tetap dapat dibuka tanpa memindai seluruh tabel. Flag
     * `dateInvalid` dipakai view untuk memberi peringatan.
     *
     * Aturan bisnis: docs/UI_REPORTS.md bagian 7.4.
     *
     * @param string|null       $date     tanggal filter `Y-m-d`, atau null
     * @param int|null          $deviceId ID mesin, atau null untuk semua
     * @param string|null       $pin      PIN mesin, atau null/string kosong untuk semua
     * @param int               $page     halaman yang diminta (mulai 1)
     * @param int               $perPage  jumlah baris per halaman
     * @param DateTimeImmutable $now      waktu aplikasi untuk tanggal bawaan
     *
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int,
     *     page: int,
     *     perPage: int,
     *     date: string,
     *     dateInvalid: bool,
     *     deviceId: int|null,
     *     pin: string,
     *     devices: list<array<string, mixed>>
     * } data laporan dan nilai filter yang sudah dinormalkan
     *
     * Contoh: filter tanggal 2026-12-11 dan PIN 1001 => hanya tap PIN itu pada hari tersebut.
     */
    public function report(
        ?string $date,
        ?int $deviceId,
        ?string $pin,
        int $page,
        int $perPage,
        DateTimeImmutable $now,
    ): array {
        $normalizedDate = $this->normalizeDate($date, $now);
        $selectedPin    = trim((string) $pin);
        $selectedDevice = $deviceId !== null && $deviceId > 0 ? $deviceId : null;
        $perPage        = max(1, $perPage);
        $total          = $this->logs->countForDate($normalizedDate['date'], $selectedDevice, $selectedPin);
        $pageCount      = max(1, (int) ceil($total / $perPage));
        $page           = min(max(1, $page), $pageCount);

        return [
            'items'       => $this->logs->findForDate(
                $normalizedDate['date'],
                $selectedDevice,
                $selectedPin,
                $perPage,
                ($page - 1) * $perPage,
            ),
            'total'       => $total,
            'page'        => $page,
            'perPage'     => $perPage,
            'date'        => $normalizedDate['date'],
            'dateInvalid' => $normalizedDate['invalid'],
            'deviceId'    => $selectedDevice,
            'pin'         => $selectedPin,
            'devices'     => $this->devices->findOptions(),
        ];
    }

    /**
     * Menormalkan tanggal filter dan menandai nilai yang tidak valid.
     *
     * @param string|null       $value tanggal masukan `Y-m-d`, atau null
     * @param DateTimeImmutable $now   waktu aplikasi untuk tanggal bawaan
     *
     * @return array{date: string, invalid: bool} tanggal terpilih dan status validitas
     */
    private function normalizeDate(?string $value, DateTimeImmutable $now): array
    {
        $value = trim((string) $value);

        if ($value === '') {
            return ['date' => $now->format(self::DATE_FORMAT), 'invalid' => false];
        }

        $parsed = DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, $value);

        if (! $parsed instanceof DateTimeImmutable || $parsed->format(self::DATE_FORMAT) !== $value) {
            return ['date' => $now->format(self::DATE_FORMAT), 'invalid' => true];
        }

        return ['date' => $value, 'invalid' => false];
    }
}
