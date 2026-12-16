<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Device\PinMappingResult;
use App\Repositories\DeviceUserRepository;
use App\Repositories\PinMappingRepository;
use DateTimeImmutable;

/**
 * Use-case pemetaan PIN mesin yang belum terdaftar ke pegawai.
 *
 * Layer: Service. Controller hanya memilih halaman dan menerjemahkan hasil;
 * validasi keberadaan pegawai, pengisian `raw_logs.employee_id`, serta
 * penambahan tanggal terdampak ke antrian kalkulasi berada di sini.
 *
 * Pemetaan hanya memperbaiki log lama. Log baru tetap dipetakan otomatis
 * lewat `employees.pin` pada endpoint ADMS, sehingga PIN pegawai perlu
 * disesuaikan di menu Pegawai bila mesin memakai PIN berbeda.
 *
 * Aturan bisnis: docs/TASKS.md T-008 dan docs/ADMS_PROTOCOL.md A5.5.
 */
final class PinMappingService
{
    /** Format tanggal masukan dan keluaran. */
    private const DATE_FORMAT = '!Y-m-d';

    /** Format keluaran tanggal setelah diurai secara ketat. */
    private const DATE_OUTPUT_FORMAT = 'Y-m-d';

    /**
     * @param PinMappingRepository $repository  akses data PIN dan pegawai
     * @param CalculationService   $calculation pengelola antrian kalkulasi
     * @param DeviceUserRepository $deviceUsers snapshot pengguna mesin yang ikut dipetakan
     */
    public function __construct(
        private readonly PinMappingRepository $repository,
        private readonly CalculationService $calculation,
        private readonly DeviceUserRepository $deviceUsers,
    ) {
    }

    /**
     * Mengambil satu halaman PIN belum terdaftar beserta ringkasan tap-nya.
     *
     * Halaman dirapikan agar URL `?page=999` tidak menampilkan halaman kosong.
     *
     * @param string $search  kata kunci PIN, atau string kosong
     * @param int    $page    nomor halaman mulai 1
     * @param int    $perPage jumlah PIN per halaman
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function listUnmappedPins(string $search, int $page, int $perPage): array
    {
        $perPage    = max(1, $perPage);
        $total      = $this->repository->countUnmappedPins($search);
        $pageCount  = max(1, (int) ceil($total / $perPage));
        $page       = min(max(1, $page), $pageCount);

        return [
            'items'   => $this->repository->findUnmappedPinPage(
                $search,
                $perPage,
                ($page - 1) * $perPage,
            ),
            'total'   => $total,
            'page'    => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Mengambil daftar pegawai untuk pilihan pada form pemetaan.
     *
     * @return list<array<string, mixed>> pegawai terurut berdasarkan nama
     */
    public function employees(): array
    {
        return $this->repository->findEmployees();
    }

    /**
     * Menghubungkan seluruh log lama satu PIN ke pegawai dan enqueue tanggalnya.
     *
     * Tanggal tap beserta H-1 diantrikan agar shift lintas hari ikut dihitung
     * ulang. Pengisian `employee_id` hanya menyentuh baris yang masih `NULL`.
     * Baris `device_users` dengan PIN sama selalu dihubungkan, termasuk saat
     * PIN tersebut tidak memiliki log lama yang belum terpetakan.
     *
     * @param string            $pin        PIN mesin yang belum terdaftar
     * @param int               $employeeId ID pegawai tujuan
     * @param DateTimeImmutable $now        waktu pemetaan
     *
     * @return PinMappingResult hasil pemetaan
     *
     * Contoh: PIN 9999 punya tap 2026-11-04 dan 2026-11-05 => antrian
     * 2026-11-03, 2026-11-04, dan 2026-11-05 untuk pegawai yang dipilih.
     */
    public function map(string $pin, int $employeeId, DateTimeImmutable $now): PinMappingResult
    {
        $pin = trim($pin);

        if ($this->repository->findEmployeeById($employeeId) === null) {
            return PinMappingResult::EmployeeNotFound;
        }

        $dates = $this->repository->findUnmappedPunchDatesByPin($pin);
        $this->deviceUsers->linkPinToEmployee($pin, $employeeId, $now);

        if ($dates === []) {
            return PinMappingResult::PinNotFound;
        }

        $pairs = [];

        foreach ($dates as $date) {
            $workDate = $this->parseDate($date);

            if (! $workDate instanceof DateTimeImmutable) {
                continue;
            }

            $pairs[] = [
                'employee_id' => $employeeId,
                'work_date'   => $workDate->format(self::DATE_OUTPUT_FORMAT),
            ];
            $pairs[] = [
                'employee_id' => $employeeId,
                'work_date'   => $workDate->modify('-1 day')->format(self::DATE_OUTPUT_FORMAT),
            ];
        }

        $this->calculation->enqueueMany($pairs, CalculationService::REASON_PIN_MAPPING, $now);
        $mapped = $this->repository->mapPinToEmployee($pin, $employeeId);

        return $mapped > 0 ? PinMappingResult::Mapped : PinMappingResult::PinNotFound;
    }

    /**
     * Mengurai tanggal database secara ketat.
     *
     * @param string $value tanggal berformat `Y-m-d`
     *
     * @return DateTimeImmutable|null tanggal valid, atau null bila tidak valid
     */
    private function parseDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $value);

        if (! $date instanceof DateTimeImmutable) {
            return null;
        }

        return $date->format(self::DATE_OUTPUT_FORMAT) === $value ? $date : null;
    }
}
