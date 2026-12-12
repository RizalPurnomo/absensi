<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Device\DeviceStatus;
use App\Domain\Report\CsvExport;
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
     * Menyiapkan berkas CSV seluruh tap pada satu tanggal sesuai filter.
     *
     * Baris diambil per potongan dari repository sehingga export tidak pernah
     * memuat seluruh log ke memori. Format tanggal dan jam mengikuti aturan
     * tampilan laporan.
     *
     * Aturan bisnis: UI_REPORTS bagian 7.4 (Export CSV).
     *
     * @param string|null       $date     tanggal filter `Y-m-d`, atau null
     * @param int|null          $deviceId ID mesin, atau null untuk semua
     * @param string|null       $pin      PIN mesin, atau null/string kosong untuk semua
     * @param DateTimeImmutable $now      waktu aplikasi untuk tanggal bawaan
     *
     * @return CsvExport nama berkas, header, dan generator baris CSV
     */
    public function export(
        ?string $date,
        ?int $deviceId,
        ?string $pin,
        DateTimeImmutable $now,
    ): CsvExport {
        $normalizedDate = $this->normalizeDate($date, $now);
        $selectedPin    = trim((string) $pin);
        $selectedDevice = $deviceId !== null && $deviceId > 0 ? $deviceId : null;

        return new CsvExport(
            'raw-data-' . $normalizedDate['date'] . '.csv',
            [
                'Waktu Tap',
                'Mesin',
                'PIN',
                'Nama Pegawai',
                'Status Mesin',
                'Verify',
                'Diterima Pada',
            ],
            $this->exportRows($normalizedDate['date'], $selectedDevice, $selectedPin),
        );
    }

    /**
     * Mengalirkan baris CSV Raw Data satu per satu.
     *
     * @param string   $date     tanggal tap `Y-m-d`
     * @param int|null $deviceId ID mesin, atau null untuk semua
     * @param string   $pin      PIN mesin, atau string kosong untuk semua
     *
     * @return iterable<int, list<string>> baris CSV siap tulis
     */
    private function exportRows(string $date, ?int $deviceId, string $pin): iterable
    {
        foreach ($this->logs->iterateForDate($date, $deviceId, $pin) as $row) {
            yield $this->exportRow($row);
        }
    }

    /**
     * Mengubah satu baris laporan menjadi sel CSV sesuai format tampilan.
     *
     * @param array<string, mixed> $row baris laporan dari repository
     *
     * @return list<string> sel CSV berurutan sesuai header
     */
    private function exportRow(array $row): array
    {
        $deviceName  = trim((string) ($row['device_name'] ?? ''));
        $serial      = (string) ($row['serial_number'] ?? '');
        $deviceLabel = $deviceName === '' ? $serial : $deviceName;
        $statusValue = (string) ($row['device_status'] ?? '');
        $statusLabel = DeviceStatus::tryFrom($statusValue)?->label() ?? $statusValue;
        $employee    = $row['employee_name'] ?? null;

        return [
            format_date(is_string($row['punch_time'] ?? null) ? $row['punch_time'] : null, 'd-m-Y H:i'),
            $deviceLabel,
            (string) ($row['pin'] ?? ''),
            $employee === null ? 'Belum terdaftar' : (string) $employee,
            $statusLabel,
            $row['verify_type'] === null ? '' : (string) (int) $row['verify_type'],
            format_date(is_string($row['received_at'] ?? null) ? $row['received_at'] : null, 'd-m-Y H:i'),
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
