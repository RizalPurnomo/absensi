<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Domain\Api\ApiNotFoundException;
use App\Domain\Api\ApiValidationException;
use App\Domain\Api\LeaveCancelRequest;
use App\Domain\Api\LeaveRequest;
use App\Domain\EmployeeException\AffectedDates;
use App\Domain\EmployeeException\ExceptionOverlap;
use App\Repositories\EmployeeExceptionRepository;
use App\Services\CalculationService;
use App\Services\EmployeeExceptionService;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use Throwable;

/**
 * Menerima dan membatalkan cuti dari aplikasi ecuti (T-045).
 *
 * Layer: Service. Menyimpan cuti langsung approved ke `employee_exceptions`
 * dengan penanda `source = 'ecuti'` dan `external_id`, menjaga idempotensi per
 * `external_id`, serta mengantrekan hari lama dan baru ke `calculation_queue`.
 * Tidak pernah menulis `attendance_daily` secara langsung.
 *
 * Aturan bisnis: docs/API.md bagian 4 dan docs/BUSINESS_RULES.md bagian 5.
 */
final class ApiLeaveService
{
    /** Format penyimpanan kolom DATETIME. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param EmployeeExceptionRepository $exceptions akses data `employee_exceptions`
     * @param CalculationService          $calculation pengantre hitung ulang kehadiran
     * @param BaseConnection<mixed, mixed> $db        koneksi untuk batas transaksi
     */
    public function __construct(
        private readonly EmployeeExceptionRepository $exceptions,
        private readonly CalculationService $calculation,
        private readonly BaseConnection $db,
    ) {
    }

    /**
     * Membuat atau memperbarui cuti ecuti secara idempoten berdasarkan `external_id`.
     *
     * Baris baru menghasilkan 201, sedangkan `external_id` yang sudah ada
     * diperbarui dan menghasilkan 200. Rentang lama dan baru sama-sama
     * diantrikan agar pergeseran tanggal/pegawai tidak meninggalkan status lama.
     *
     * Aturan bisnis: docs/API.md bagian 4.1 dan docs/BUSINESS_RULES.md bagian 5.
     *
     * @param LeaveRequest       $request permintaan tervalidasi
     * @param DateTimeImmutable  $now     waktu penyimpanan
     *
     * @return array{statusCode: int, data: array<string, mixed>} status HTTP dan isi `data`
     *
     * @throws ApiValidationException bila pegawai/jenis tidak ada atau terjadi tumpang tindih
     * @throws Throwable bila transaksi database gagal
     *
     * Contoh: external_id ECUTI-1 baru untuk E001 tanggal 2026-12-21 s.d. 23 =>
     * 201 dengan `status = approved` dan 3 pasangan di `calculation_queue`.
     */
    public function create(LeaveRequest $request, DateTimeImmutable $now): array
    {
        $employeeId = $this->exceptions->findEmployeeIdByNo($request->employeeNo);

        if ($employeeId === null) {
            throw new ApiValidationException(['employee_no' => 'Pegawai dengan nomor ini tidak ditemukan.']);
        }

        $typeId = $this->exceptions->findActiveTypeIdByCode($request->leaveType);

        if ($typeId === null) {
            throw new ApiValidationException(['leave_type' => 'Jenis cuti tidak ditemukan atau nonaktif.']);
        }

        $timestamp = $now->format(self::DATETIME_FORMAT);
        $data      = [
            'employee_id'       => $employeeId,
            'exception_type_id' => $typeId,
            'start_date'        => $request->startDate,
            'end_date'          => $request->endDate,
            'start_time'        => $request->startTime,
            'end_time'          => $request->endTime,
            'reason'            => $request->reason,
        ];

        $this->db->transBegin();

        try {
            $existing = $this->exceptions->findBySourceExternal(LeaveRequest::SOURCE, $request->externalId);
            $excludeId = $existing === null ? null : (int) $existing['id'];

            $this->assertNoOverlap($employeeId, $request, $excludeId);

            if ($existing === null) {
                $id         = $this->exceptions->insert($data + [
                    'source'      => LeaveRequest::SOURCE,
                    'external_id' => $request->externalId,
                    'status'      => EmployeeExceptionService::STATUS_APPROVED,
                    'approved_by' => null,
                    'approved_at' => $timestamp,
                    'created_at'  => $timestamp,
                ]);
                $statusCode = 201;
            } else {
                $id = $excludeId;
                $this->exceptions->update($id, $data + ['updated_at' => $timestamp]);
                $this->exceptions->updateStatus(
                    $id,
                    EmployeeExceptionService::STATUS_APPROVED,
                    null,
                    $timestamp,
                    $timestamp,
                );
                $this->enqueueRange(
                    (int) $existing['employee_id'],
                    (string) $existing['start_date'],
                    (string) $existing['end_date'],
                    $now,
                );
                $statusCode = 200;
            }

            $this->enqueueRange($employeeId, $request->startDate, $request->endDate, $now);
            $this->db->transCommit();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        return [
            'statusCode' => $statusCode,
            'data'       => [
                'id'                  => $id,
                'external_id'         => $request->externalId,
                'employee_id'         => $employeeId,
                'exception_type_code' => $request->leaveType,
                'start_date'          => $request->startDate,
                'end_date'            => $request->endDate,
                'reason'              => $request->reason,
                'status'              => EmployeeExceptionService::STATUS_APPROVED,
                'source'              => LeaveRequest::SOURCE,
            ],
        ];
    }

    /**
     * Membatalkan cuti ecuti berdasarkan `external_id` dan mengantrekan ulang harinya.
     *
     * Pengulangan pembatalan pada cuti yang sudah rejected tetap mengembalikan
     * status `rejected` tanpa error (idempoten).
     *
     * Aturan bisnis: docs/API.md bagian 4.2 dan docs/BUSINESS_RULES.md bagian 5.
     *
     * @param LeaveCancelRequest $request permintaan tervalidasi
     * @param DateTimeImmutable  $now     waktu pembatalan
     *
     * @return array<string, mixed> isi `data` respons pembatalan
     *
     * @throws ApiNotFoundException bila `external_id` tidak ditemukan untuk sumber ecuti
     * @throws Throwable bila transaksi database gagal
     */
    public function cancel(LeaveCancelRequest $request, DateTimeImmutable $now): array
    {
        $existing = $this->exceptions->findBySourceExternal(LeaveRequest::SOURCE, $request->externalId);

        if ($existing === null) {
            throw new ApiNotFoundException('Cuti dengan external_id tersebut tidak ditemukan.');
        }

        $this->db->transBegin();

        try {
            if ((string) $existing['status'] !== EmployeeExceptionService::STATUS_REJECTED) {
                $this->exceptions->updateStatus(
                    (int) $existing['id'],
                    EmployeeExceptionService::STATUS_REJECTED,
                    null,
                    null,
                    $now->format(self::DATETIME_FORMAT),
                );
            }

            $this->enqueueRange(
                (int) $existing['employee_id'],
                (string) $existing['start_date'],
                (string) $existing['end_date'],
                $now,
            );
            $this->db->transCommit();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        return [
            'external_id' => $request->externalId,
            'status'      => EmployeeExceptionService::STATUS_REJECTED,
        ];
    }

    /**
     * Menolak cuti bila bertumpang tindih dengan exception approved lain.
     *
     * Baris dengan `external_id` yang sama dikecualikan agar pembaruan idempoten
     * tidak menganggap dirinya sendiri sebagai tumpang tindih.
     *
     * @param int          $employeeId ID pegawai
     * @param LeaveRequest $request    permintaan cuti
     * @param int|null     $excludeId  ID baris yang sedang diperbarui, atau null
     *
     * @throws ApiValidationException bila ada irisan dengan exception approved lain
     */
    private function assertNoOverlap(int $employeeId, LeaveRequest $request, ?int $excludeId): void
    {
        $rows = $this->exceptions->findApprovedOverlaps(
            $employeeId,
            $request->startDate,
            $request->endDate,
            $excludeId,
        );

        $partial = [
            'start_time' => $request->startTime,
            'end_time'   => $request->endTime,
        ];

        if (ExceptionOverlap::exists($rows, $partial)) {
            throw new ApiValidationException(['start_date' => 'Bertumpang tindih dengan exception approved lain.']);
        }
    }

    /**
     * Mengantrekan seluruh tanggal pada rentang yang terdampak.
     *
     * @param int               $employeeId ID pegawai
     * @param string            $startDate  tanggal mulai `Y-m-d`
     * @param string            $endDate    tanggal selesai `Y-m-d`
     * @param DateTimeImmutable $now        waktu penambahan antrian
     */
    private function enqueueRange(int $employeeId, string $startDate, string $endDate, DateTimeImmutable $now): void
    {
        $pairs = AffectedDates::pairs($employeeId, $startDate, $endDate);

        $this->calculation->enqueueMany($pairs, CalculationService::REASON_EXCEPTION, $now);
    }
}
