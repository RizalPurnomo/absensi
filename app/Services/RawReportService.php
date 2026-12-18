<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Attendance\PeriodRange;
use App\Domain\Device\DeviceStatus;
use App\Domain\Report\CsvExport;
use App\Repositories\DeviceRepository;
use App\Repositories\DeviceUserRepository;
use App\Repositories\RawLogRepository;
use DateTimeImmutable;

/**
 * Menyediakan data laporan Raw Data: filter rentang tanggal, mesin, dan
 * pegawai (berdasarkan PIN tarikan mesin) dengan paginasi sisi server.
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
     * @param RawLogRepository     $logs        data tap mentah beserta mesin dan pegawai
     * @param DeviceRepository     $devices     pilihan mesin pada form filter
     * @param DeviceUserRepository $deviceUsers pilihan pegawai hasil tarikan mesin
     */
    public function __construct(
        private readonly RawLogRepository $logs,
        private readonly DeviceRepository $devices,
        private readonly DeviceUserRepository $deviceUsers,
    ) {
    }

    /**
     * Mengambil satu halaman laporan Raw Data.
     *
     * Rentang kosong atau tidak valid diganti tanggal hari ini agar halaman
     * pertama tetap dapat dibuka tanpa memindai seluruh tabel. Flag
     * `periodInvalid` dipakai view untuk memberi peringatan.
     *
     * Aturan bisnis: docs/UI_REPORTS.md bagian 7.4.
     *
     * @param string|null              $periodStart tanggal awal `Y-m-d`, atau null
     * @param string|null              $periodEnd   tanggal akhir `Y-m-d`, atau null
     * @param int|null                 $deviceId    ID mesin, atau null untuk semua
     * @param string|list<string>|null $pins        PIN atau daftar PIN, atau null untuk semua
     * @param int                      $page        halaman yang diminta (mulai 1)
     * @param int                      $perPage     jumlah baris per halaman
     * @param DateTimeImmutable        $now         waktu aplikasi untuk tanggal bawaan
     *
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int,
     *     page: int,
     *     perPage: int,
     *     periodStart: string,
     *     periodEnd: string,
     *     periodInvalid: bool,
     *     deviceId: int|null,
     *     pins: list<string>,
     *     devices: list<array<string, mixed>>,
     *     deviceUsers: list<array{pin: string, name: string|null}>
     * } data laporan dan nilai filter yang sudah dinormalkan
     *
     * Contoh: filter 2026-12-10 s.d. 2026-12-11 dan PIN ['1001', '2002'] => tap PIN tersebut pada rentang itu.
     */
    public function report(
        ?string $periodStart,
        ?string $periodEnd,
        ?int $deviceId,
        string|array|null $pins,
        int $page,
        int $perPage,
        DateTimeImmutable $now,
    ): array {
        $period         = $this->normalizePeriod($periodStart, $periodEnd, $now);
        $selectedPins   = $this->normalizePins($pins);
        $selectedDevice = $deviceId !== null && $deviceId > 0 ? $deviceId : null;
        $perPage        = max(1, $perPage);
        $total          = $this->logs->countForRange(
            $period['start'],
            $period['end'],
            $selectedDevice,
            $selectedPins,
        );
        $pageCount      = max(1, (int) ceil($total / $perPage));
        $page           = min(max(1, $page), $pageCount);

        return [
            'items'         => $this->logs->findForRange(
                $period['start'],
                $period['end'],
                $selectedDevice,
                $selectedPins,
                $perPage,
                ($page - 1) * $perPage,
            ),
            'total'         => $total,
            'page'          => $page,
            'perPage'       => $perPage,
            'periodStart'   => $period['start'],
            'periodEnd'     => $period['end'],
            'periodInvalid' => $period['invalid'],
            'deviceId'      => $selectedDevice,
            'pins'          => $selectedPins,
            'devices'       => $this->devices->findOptions(),
            'deviceUsers'   => $this->deviceUsers->findFilterOptions(),
        ];
    }

    /**
     * Menyiapkan berkas CSV seluruh tap pada rentang tanggal sesuai filter.
     *
     * Baris diambil per potongan dari repository sehingga export tidak pernah
     * memuat seluruh log ke memori. Format tanggal dan jam mengikuti aturan
     * tampilan laporan.
     *
     * Aturan bisnis: UI_REPORTS bagian 7.4 (Export CSV).
     *
     * @param string|null              $periodStart tanggal awal `Y-m-d`, atau null
     * @param string|null              $periodEnd   tanggal akhir `Y-m-d`, atau null
     * @param int|null                 $deviceId    ID mesin, atau null untuk semua
     * @param string|list<string>|null $pins        PIN atau daftar PIN, atau null untuk semua
     * @param DateTimeImmutable        $now         waktu aplikasi untuk tanggal bawaan
     *
     * @return CsvExport nama berkas, header, dan generator baris CSV
     */
    public function export(
        ?string $periodStart,
        ?string $periodEnd,
        ?int $deviceId,
        string|array|null $pins,
        DateTimeImmutable $now,
    ): CsvExport {
        $period         = $this->normalizePeriod($periodStart, $periodEnd, $now);
        $selectedPins   = $this->normalizePins($pins);
        $selectedDevice = $deviceId !== null && $deviceId > 0 ? $deviceId : null;
        $filename       = $period['start'] === $period['end']
            ? 'raw-data-' . $period['start'] . '.csv'
            : 'raw-data-' . $period['start'] . '_' . $period['end'] . '.csv';

        return new CsvExport(
            $filename,
            [
                'Waktu Tap',
                'Mesin',
                'PIN',
                'Nama Pegawai',
                'Status Mesin',
                'Verify',
                'Diterima Pada',
            ],
            $this->exportRows($period['start'], $period['end'], $selectedDevice, $selectedPins),
        );
    }

    /**
     * Mengalirkan baris CSV Raw Data satu per satu.
     *
     * @param string       $startDate tanggal awal `Y-m-d`
     * @param string       $endDate   tanggal akhir `Y-m-d`
     * @param int|null     $deviceId  ID mesin, atau null untuk semua
     * @param list<string> $pins      daftar PIN, atau kosong untuk semua
     *
     * @return iterable<int, list<string>> baris CSV siap tulis
     */
    private function exportRows(string $startDate, string $endDate, ?int $deviceId, array $pins): iterable
    {
        foreach ($this->logs->iterateForRange($startDate, $endDate, $deviceId, $pins) as $row) {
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
        $deviceName     = trim((string) ($row['device_name'] ?? ''));
        $serial         = (string) ($row['serial_number'] ?? '');
        $deviceLabel    = $deviceName === '' ? $serial : $deviceName;
        $statusValue    = (string) ($row['device_status'] ?? '');
        $statusLabel    = DeviceStatus::tryFrom($statusValue)?->label() ?? $statusValue;
        $employee       = $row['employee_name'] ?? null;
        $deviceUserName = trim((string) ($row['device_user_name'] ?? ''));
        $displayName    = $employee !== null
            ? (string) $employee
            : ($deviceUserName !== '' ? $deviceUserName : 'Belum terdaftar');

        return [
            format_date(is_string($row['punch_time'] ?? null) ? $row['punch_time'] : null, 'd-m-Y H:i'),
            $deviceLabel,
            (string) ($row['pin'] ?? ''),
            $displayName,
            $statusLabel,
            $row['verify_type'] === null ? '' : (string) (int) $row['verify_type'],
            format_date(is_string($row['received_at'] ?? null) ? $row['received_at'] : null, 'd-m-Y H:i'),
        ];
    }

    /**
     * Menormalkan rentang tanggal filter dan menandai masukan yang tidak valid.
     *
     * @param string|null       $periodStart tanggal awal masukan `Y-m-d`, atau null
     * @param string|null       $periodEnd   tanggal akhir masukan `Y-m-d`, atau null
     * @param DateTimeImmutable $now         waktu aplikasi untuk tanggal bawaan
     *
     * @return array{start: string, end: string, invalid: bool} rentang terpilih dan status validitas
     */
    private function normalizePeriod(?string $periodStart, ?string $periodEnd, DateTimeImmutable $now): array
    {
        $startText = trim((string) $periodStart);
        $endText   = trim((string) $periodEnd);
        $today     = $now->format(self::DATE_FORMAT);

        if ($startText === '' && $endText === '') {
            return ['start' => $today, 'end' => $today, 'invalid' => false];
        }

        $range = PeriodRange::fromStrings($startText, $endText);

        if ($range !== null) {
            return ['start' => $range->start(), 'end' => $range->end(), 'invalid' => false];
        }

        return ['start' => $today, 'end' => $today, 'invalid' => true];
    }

    /**
     * Menormalkan satu atau beberapa PIN menjadi daftar PIN unik tanpa nilai kosong.
     *
     * @param string|list<string>|null $pins masukan PIN dari filter
     *
     * @return list<string> daftar PIN unik yang sudah dipangkas
     */
    private function normalizePins(string|array|null $pins): array
    {
        $raw = is_array($pins) ? $pins : ($pins === null ? [] : [$pins]);
        $map = [];

        foreach ($raw as $item) {
            if (! is_string($item)) {
                continue;
            }

            $trimmed = trim($item);

            if ($trimmed !== '') {
                $map[$trimmed] = true;
            }
        }

        return array_keys($map);
    }
}
