<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Attendance\AttendanceCalculator;
use App\Domain\Attendance\CalculationBatchResult;
use App\Domain\Attendance\DayContext;
use App\Domain\Attendance\DayResult;
use App\Repositories\AdmsRepository;
use App\Repositories\AttendanceDailyRepository;
use App\Repositories\CalculationQueueRepository;
use App\Repositories\CalculationRunRepository;
use App\Repositories\EmployeeRepository;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Mengelola antrian dan eksekusi kalkulasi kehadiran.
 *
 * Layer: Service. `enqueue()` dipakai sumber perubahan data (log, jadwal,
 * libur, exception, shift, aktivasi device) agar pasangan pegawai-tanggal yang
 * terdampak masuk antrian secara idempoten. `processBatch()` adalah inti worker
 * `attendance:calculate`: mengambil batch dengan `SKIP LOCKED`, merakit konteks,
 * menghitung, menulis `attendance_daily`, menandai `raw_logs.processed_at`, lalu
 * menghapus pasangan dari antrian dalam satu transaksi.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §5 dan docs/ARCHITECTURE.md §3.4.
 */
final class CalculationService
{
    /** Jumlah pasangan bawaan yang diproses satu kali eksekusi worker. */
    public const DEFAULT_BATCH_SIZE = 200;

    /** Pemicu eksekusi dari cron. */
    public const TRIGGER_CRON = 'cron';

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

    /** Alasan antrian saat pekerjaan malam meng-enqueue seluruh pegawai aktif. */
    public const REASON_NIGHTLY = 'nightly';

    /** Format tanggal yang dipakai antrian. */
    private const DATE_FORMAT = 'Y-m-d';

    /** Format waktu hasil kalkulasi. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param CalculationQueueRepository $queue          akses data antrian
     * @param DayContextBuilder          $contextBuilder perakit konteks harian
     * @param AttendanceCalculator       $calculator     mesin kalkulasi harian
     * @param AttendanceDailyRepository  $attendance     akses tulis `attendance_daily`
     * @param AdmsRepository             $logs           akses tap `raw_logs`
     * @param CalculationRunRepository   $runs           audit eksekusi batch
     * @param EmployeeRepository         $employees      daftar pegawai aktif untuk nightly
     * @param BaseConnection<mixed, mixed> $db           koneksi untuk batas transaksi batch
     */
    public function __construct(
        private readonly CalculationQueueRepository $queue,
        private readonly DayContextBuilder $contextBuilder,
        private readonly AttendanceCalculator $calculator,
        private readonly AttendanceDailyRepository $attendance,
        private readonly AdmsRepository $logs,
        private readonly CalculationRunRepository $runs,
        private readonly EmployeeRepository $employees,
        private readonly BaseConnection $db,
    ) {
    }

    /**
     * Menambahkan satu pasangan pegawai-tanggal ke antrian.
     *
     * @param int               $employeeId ID pegawai
     * @param string            $workDate   tanggal kerja `Y-m-d`
     * @param string            $reason     alasan singkat perubahan
     * @param DateTimeImmutable $now        waktu penambahan
     */
    public function enqueue(int $employeeId, string $workDate, string $reason, DateTimeImmutable $now): void
    {
        $this->enqueueMany(
            [['employee_id' => $employeeId, 'work_date' => $workDate]],
            $reason,
            $now,
        );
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

    /**
     * Meng-enqueue seluruh pegawai aktif untuk H-1 dan hari ini.
     *
     * Pasangan yang sudah ada di antrian tidak menumpuk karena unique key.
     *
     * @param DateTimeImmutable $now waktu eksekusi pekerjaan malam
     *
     * @return int jumlah pasangan yang dibentuk sebelum deduplikasi
     */
    public function enqueueNightly(DateTimeImmutable $now): int
    {
        $today     = $now->setTime(0, 0, 0);
        $yesterday = $today->modify('-1 day');
        $pairs     = [];

        foreach ($this->employees->findActiveIds() as $employeeId) {
            $pairs[] = [
                'employee_id' => $employeeId,
                'work_date'   => $yesterday->format(self::DATE_FORMAT),
            ];
            $pairs[] = [
                'employee_id' => $employeeId,
                'work_date'   => $today->format(self::DATE_FORMAT),
            ];
        }

        $this->enqueueMany($pairs, self::REASON_NIGHTLY, $now);

        return count($pairs);
    }

    /**
     * Memproses satu batch antrian dalam satu transaksi.
     *
     * Seluruh baris batch dikunci dengan `FOR UPDATE SKIP LOCKED` sehingga
     * worker lain tidak mengambil pasangan yang sama. Bila satu pasangan gagal,
     * seluruh batch di-rollback dan pasangan tetap berada di antrian untuk
     * dicoba lagi pada eksekusi berikutnya.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 3 butir 1 dan bagian 5.
     *
     * @param int               $batchSize   jumlah maksimum pasangan
     * @param DateTimeImmutable $now         waktu kalkulasi
     * @param string            $triggeredBy pemicu eksekusi untuk audit
     *
     * @return CalculationBatchResult ringkasan batch
     *
     * @throws InvalidArgumentException bila ukuran batch tidak positif
     * @throws Throwable bila pemrosesan batch gagal
     */
    public function processBatch(
        int $batchSize,
        DateTimeImmutable $now,
        string $triggeredBy = self::TRIGGER_CRON,
    ): CalculationBatchResult {
        if ($batchSize <= 0) {
            throw new InvalidArgumentException('Ukuran batch kalkulasi harus lebih dari nol.');
        }

        $fallbackDate = $now->format(self::DATE_FORMAT);
        $periodStart  = $fallbackDate;
        $periodEnd    = $fallbackDate;
        $processed    = 0;
        $written      = 0;
        $skipped      = 0;

        $this->db->transBegin();

        try {
            $rows = $this->queue->lockBatch($batchSize);

            if ($rows === []) {
                $this->db->transCommit();

                return new CalculationBatchResult(0, 0, 0);
            }

            $periodStart = min(array_column($rows, 'work_date'));
            $periodEnd   = max(array_column($rows, 'work_date'));
            $runId       = $this->runs->start($triggeredBy, $periodStart, $periodEnd, $now);

            foreach ($rows as $row) {
                $processed++;

                if ($this->processPair($row['employee_id'], $row['work_date'], $now)) {
                    $written++;
                    continue;
                }

                $skipped++;
            }

            $this->queue->deleteByIds(array_column($rows, 'id'));
            $this->runs->finish($runId, CalculationRunRepository::STATUS_SUCCESS, [
                'processed' => $processed,
                'written'   => $written,
                'skipped'   => $skipped,
            ], $now);

            $this->db->transCommit();

            return new CalculationBatchResult($processed, $written, $skipped);
        } catch (Throwable $exception) {
            $this->db->transRollback();
            $this->recordFailure(
                $triggeredBy,
                $periodStart,
                $periodEnd,
                $now,
                $exception,
                $processed,
                $written,
                $skipped,
            );

            throw $exception;
        }
    }

    /**
     * Menghitung dan menyimpan satu pasangan pegawai-tanggal.
     *
     * @param int               $employeeId ID pegawai
     * @param string            $workDate   tanggal kerja `Y-m-d`
     * @param DateTimeImmutable $now        waktu kalkulasi
     *
     * @return bool true bila baris `attendance_daily` ditulis, false bila dilewati
     */
    private function processPair(int $employeeId, string $workDate, DateTimeImmutable $now): bool
    {
        $context = $this->contextBuilder->build($employeeId, new DateTimeImmutable($workDate));

        if ($context === null) {
            return false;
        }

        $result = $this->calculator->calculate($context, $now);
        $written = $this->attendance->save(
            $employeeId,
            $workDate,
            $this->buildRow($context, $result, $now),
            $now,
        );

        $this->logs->markProcessedByDate($employeeId, $workDate, $now);

        return $written;
    }

    /**
     * Memetakan konteks dan hasil kalkulasi menjadi kolom `attendance_daily`.
     *
     * Snapshot jam shift memakai jam resmi (bukan jam efektif exception) agar
     * histori tidak berubah ketika shift diedit di kemudian hari.
     *
     * @param DayContext        $context konteks hari
     * @param DayResult         $result  hasil kalkulasi
     * @param DateTimeImmutable $now     waktu kalkulasi
     *
     * @return array<string, mixed> kolom siap disimpan
     */
    private function buildRow(DayContext $context, DayResult $result, DateTimeImmutable $now): array
    {
        $shift = $context->shift;

        return [
            'shift_id'            => $shift?->id,
            'shift_start'         => $shift?->startOn($context->workDate)->format(self::DATETIME_FORMAT),
            'shift_end'           => $shift?->endOn($context->workDate)->format(self::DATETIME_FORMAT),
            'first_in'            => $result->firstIn?->format(self::DATETIME_FORMAT),
            'last_out'            => $result->lastOut?->format(self::DATETIME_FORMAT),
            'punch_count'         => $result->punchCount,
            'status'              => $result->status->value,
            'exception_type_id'   => $result->exceptionTypeId,
            'late_minutes'        => $result->lateMinutes,
            'early_leave_minutes' => $result->earlyLeaveMinutes,
            'work_minutes'        => $result->workMinutes,
            'overtime_minutes'    => $result->overtimeMinutes,
            'calculated_at'       => $now->format(self::DATETIME_FORMAT),
        ];
    }

    /**
     * Mencatat eksekusi batch yang gagal di luar transaksi yang sudah di-rollback.
     *
     * Kegagalan pencatatan audit tidak boleh menutupi galat utama, sehingga
     * hanya dicatat ke log aplikasi.
     *
     * @param string            $triggeredBy pemicu eksekusi
     * @param string            $periodStart tanggal awal periode `Y-m-d`
     * @param string            $periodEnd   tanggal akhir periode `Y-m-d`
     * @param DateTimeImmutable $now         waktu kalkulasi
     * @param Throwable         $exception   galat yang menggagalkan batch
     * @param int               $processed   jumlah pasangan yang sempat diproses
     * @param int               $written     jumlah baris yang sempat ditulis
     * @param int               $skipped     jumlah pasangan yang dilewati
     */
    private function recordFailure(
        string $triggeredBy,
        string $periodStart,
        string $periodEnd,
        DateTimeImmutable $now,
        Throwable $exception,
        int $processed,
        int $written,
        int $skipped,
    ): void {
        try {
            $runId = $this->runs->start($triggeredBy, $periodStart, $periodEnd, $now);
            $this->runs->finish($runId, CalculationRunRepository::STATUS_FAILED, [
                'processed' => $processed,
                'written'   => $written,
                'skipped'   => $skipped,
                'error'     => $exception->getMessage(),
            ], $now);
        } catch (Throwable $loggingException) {
            log_message('error', 'Gagal mencatat calculation_runs: {message}', [
                'message' => $loggingException->getMessage(),
            ]);
        }
    }
}
