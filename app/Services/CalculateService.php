<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Attendance\AttendanceOverrideResult;
use App\Domain\Attendance\AttendanceStatus;
use App\Domain\Attendance\PayrollPeriodResult;
use App\Domain\Attendance\PeriodRange;
use App\Repositories\AttendanceDailyRepository;
use App\Repositories\CalculationQueueRepository;
use App\Repositories\CalculationRunRepository;
use App\Repositories\DepartmentRepository;
use App\Repositories\EmployeeRepository;
use App\Repositories\PayrollPeriodRepository;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use Throwable;

/**
 * Menyediakan data dan aksi halaman Calculate: hitung ulang manual, override
 * baris kehadiran, serta kunci dan buka kunci periode payroll.
 *
 * Layer: Service. Controller hanya menerjemahkan input tervalidasi dan hasil
 * enum menjadi flash message; seluruh aturan koreksi, audit, dan penguncian
 * berada di sini.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md §5 dan §7, docs/UI_REPORTS.md §7.3.
 */
final class CalculateService
{
    /** Alasan antrian saat hitung ulang dipicu manual dari halaman Calculate. */
    public const REASON_MANUAL = 'manual';

    /** Jumlah eksekusi kalkulasi terakhir yang ditampilkan. */
    public const RECENT_RUNS = 10;

    /** Jumlah periode payroll terakhir yang ditampilkan. */
    public const RECENT_PERIODS = 10;

    /** Panjang maksimum catatan manual (`attendance_daily.manual_note`). */
    public const MAX_NOTE_LENGTH = 255;

    /** Role yang boleh memaksa kunci dan membuka kunci periode. */
    public const ROLE_ADMIN = 'admin';

    /** Status yang membuat periode belum boleh dikunci. */
    private const CORRECTION_STATUSES = ['INCOMPLETE', 'PENDING'];

    /** Kolom menit yang dapat dikoreksi manual. */
    private const MINUTE_FIELDS = [
        'late_minutes',
        'early_leave_minutes',
        'work_minutes',
        'overtime_minutes',
    ];

    /** Format tanggal yang dipakai database dan antrian. */
    private const DATE_FORMAT = 'Y-m-d';

    /** Format waktu audit. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param EmployeeRepository         $employees    daftar pegawai aktif pada periode
     * @param DepartmentRepository       $departments  pilihan departemen halaman
     * @param AttendanceDailyRepository  $attendance   baris kehadiran, koreksi, dan penguncian
     * @param CalculationQueueRepository $queue        jumlah antrian yang masih tertunda
     * @param CalculationRunRepository   $runs         riwayat eksekusi kalkulasi
     * @param PayrollPeriodRepository    $periods      periode payroll dan status kuncinya
     * @param AuditService               $audit        jejak audit override dan penguncian
     * @param CalculationService         $calculation  penambahan pasangan ke antrian
     * @param BaseConnection<mixed, mixed> $db         koneksi untuk transaksi kunci periode
     */
    public function __construct(
        private readonly EmployeeRepository $employees,
        private readonly DepartmentRepository $departments,
        private readonly AttendanceDailyRepository $attendance,
        private readonly CalculationQueueRepository $queue,
        private readonly CalculationRunRepository $runs,
        private readonly PayrollPeriodRepository $periods,
        private readonly AuditService $audit,
        private readonly CalculationService $calculation,
        private readonly BaseConnection $db,
    ) {
    }

    /**
     * Mengambil seluruh data yang ditampilkan halaman Calculate.
     *
     * Aturan bisnis: docs/UI_REPORTS.md §7.3 (antrian, hasil kalkulasi, koreksi,
     * dan peringatan pegawai tanpa jadwal).
     *
     * @param PeriodRange $period       periode yang dipilih
     * @param int|null    $departmentId ID departemen, atau null untuk semua
     * @param int         $page         halaman daftar koreksi (mulai 1)
     * @param int         $perPage      jumlah baris koreksi per halaman
     *
     * @return array{
     *     corrections: list<array<string, mixed>>,
     *     totalCorrections: int,
     *     page: int,
     *     perPage: int,
     *     withoutSchedule: list<array<string, mixed>>,
     *     queueCount: int,
     *     runs: list<array<string, mixed>>,
     *     periods: list<array<string, mixed>>,
     *     departments: list<array<string, mixed>>,
     *     period: array<string, mixed>|null,
     *     pendingCount: int
     * }
     */
    public function overview(
        PeriodRange $period,
        ?int $departmentId,
        int $page,
        int $perPage,
    ): array {
        $perPage   = max(1, $perPage);
        $total     = $this->attendance->countCorrections($period->start(), $period->end(), $departmentId);
        $pageCount = max(1, (int) ceil($total / $perPage));
        $page      = min(max(1, $page), $pageCount);
        $offset    = ($page - 1) * $perPage;

        return [
            'corrections'      => $this->attendance->findCorrections(
                $period->start(),
                $period->end(),
                $departmentId,
                $perPage,
                $offset,
            ),
            'totalCorrections' => $total,
            'page'             => $page,
            'perPage'          => $perPage,
            'withoutSchedule'  => $this->attendance->findEmployeesWithoutSchedule(
                $period->start(),
                $period->end(),
                $departmentId,
            ),
            'queueCount'       => $this->queue->countAll(),
            'runs'             => $this->runs->findRecent(self::RECENT_RUNS),
            'periods'          => $this->periods->findRecent(self::RECENT_PERIODS),
            'departments'      => $this->departments->findAll(),
            'period'           => $this->periods->findByRange($period->start(), $period->end()),
            'pendingCount'     => $this->attendance->countByStatuses(
                $period->start(),
                $period->end(),
                self::CORRECTION_STATUSES,
            ),
        ];
    }

    /**
     * Mengantrikan seluruh pasangan pegawai-tanggal pada periode terpilih.
     *
     * Hanya pegawai aktif yang masa kerjanya beririsan dengan periode yang
     * dimasukkan, dan tanggal di luar `join_date`/`resign_date` dilewati.
     *
     * Aturan bisnis: docs/BUSINESS_RULES.md §5 (pemicu hitung ulang dan masa kerja).
     *
     * @param PeriodRange $period       periode yang dihitung ulang
     * @param int|null    $departmentId ID departemen, atau null untuk semua
     * @param DateTimeImmutable $now    waktu enqueue
     *
     * @return int jumlah pasangan yang dibentuk sebelum deduplikasi
     *
     * Contoh: 2 pegawai aktif × 3 hari => 6 pasangan.
     */
    public function enqueuePeriod(PeriodRange $period, ?int $departmentId, DateTimeImmutable $now): int
    {
        $dates = $period->dates();
        $pairs = [];

        foreach ($this->employees->findActiveForPeriod($departmentId, $period->start(), $period->end()) as $employee) {
            foreach ($dates as $date) {
                if (! $this->isWithinEmployment($date, $employee['join_date'], $employee['resign_date'])) {
                    continue;
                }

                $pairs[] = [
                    'employee_id' => $employee['id'],
                    'work_date'   => $date,
                ];
            }
        }

        $this->calculation->enqueueMany($pairs, self::REASON_MANUAL, $now);

        return count($pairs);
    }

    /**
     * Memproses satu batch antrian kalkulasi untuk dipicu dari UI web.
     *
     * Method ini adalah pembungkus tipis agar UI dapat memproses antrian tanpa
     * terminal: satu pemanggilan = satu batch `CalculationService::processBatch()`.
     * Pemanggil (controller/JS) mengulang panggilan sampai `done` bernilai true.
     * Antrian yang diproses bersifat global (sesuai kartu sisa antrian).
     *
     * Aturan bisnis: docs/BUSINESS_RULES.md §5 dan docs/UI_REPORTS.md §7.3.
     *
     * @param int               $limit       ukuran batch (dibatasi 1..500)
     * @param string            $triggeredBy identitas pemicu untuk `calculation_runs`
     * @param DateTimeImmutable $now         waktu proses
     *
     * @return array{
     *     processed: int,
     *     written: int,
     *     skipped: int,
     *     remaining: int,
     *     remainingBefore: int,
     *     done: bool,
     *     lastRun: array<string, mixed>|null
     * } ringkasan batch dan sisa antrian
     */
    public function processQueue(int $limit, string $triggeredBy, DateTimeImmutable $now): array
    {
        $limit           = max(1, min(500, $limit));
        $remainingBefore = $this->queue->countAll();

        if ($remainingBefore === 0) {
            return [
                'processed'       => 0,
                'written'         => 0,
                'skipped'         => 0,
                'remaining'       => 0,
                'remainingBefore' => 0,
                'done'            => true,
                'lastRun'         => $this->runs->findRecent(1)[0] ?? null,
            ];
        }

        $result    = $this->calculation->processBatch($limit, $now, $triggeredBy);
        $remaining = $this->queue->countAll();

        return [
            'processed'       => $result->processed,
            'written'         => $result->written,
            'skipped'         => $result->skipped,
            'remaining'       => $remaining,
            'remainingBefore' => $remainingBefore,
            'done'            => $remaining === 0,
            'lastRun'         => $this->runs->findRecent(1)[0] ?? null,
        ];
    }

    /**
     * Mengembalikan jumlah sisa pasangan pada antrian kalkulasi global.
     *
     * Dipakai endpoint proses/UI untuk menampilkan sisa antrian saat terjadi
     * kegagalan batch.
     *
     * @return int jumlah baris `calculation_queue`
     */
    public function queueCount(): int
    {
        return $this->queue->countAll();
    }

    /**
     * Menyimpan override manual satu baris kehadiran beserta audit log.
     *
     * Field yang kosong tidak diubah; minimal satu status atau menit harus
     * diisi. Baris pada periode terkunci ditolak agar hasil payroll tidak
     * berubah diam-diam.
     *
     * Aturan bisnis: docs/BUSINESS_RULES.md §5 (override manual).
     *
     * @param int                  $employeeId ID pegawai
     * @param string               $workDate   tanggal kerja `Y-m-d`
     * @param array<string, mixed> $input      nilai form override
     * @param int|null             $userId     ID pengguna yang mengoreksi
     * @param string|null          $ipAddress  alamat IP pengguna
     * @param DateTimeImmutable    $now        waktu koreksi
     *
     * @return AttendanceOverrideResult hasil penyimpanan
     */
    public function override(
        int $employeeId,
        string $workDate,
        array $input,
        ?int $userId,
        ?string $ipAddress,
        DateTimeImmutable $now,
    ): AttendanceOverrideResult {
        if (! $this->isValidDate($workDate)) {
            return AttendanceOverrideResult::InvalidDate;
        }

        $row = $this->attendance->findByEmployeeDate($employeeId, $workDate);

        if ($row === null) {
            return AttendanceOverrideResult::NotFound;
        }

        if ((int) ($row['is_locked'] ?? 0) === 1) {
            return AttendanceOverrideResult::Locked;
        }

        $note = trim((string) ($input['manual_note'] ?? ''));

        if ($note === '') {
            return AttendanceOverrideResult::NoteRequired;
        }

        if (mb_strlen($note) > self::MAX_NOTE_LENGTH) {
            return AttendanceOverrideResult::InvalidNote;
        }

        $status = trim((string) ($input['status'] ?? ''));

        if ($status !== '' && AttendanceStatus::tryFrom($status) === null) {
            return AttendanceOverrideResult::InvalidStatus;
        }

        $minutes = $this->normalizeMinutes($input);

        if ($minutes === null) {
            return AttendanceOverrideResult::InvalidMinutes;
        }

        if ($status === '' && $minutes === []) {
            return AttendanceOverrideResult::NoChanges;
        }

        $values = $minutes;

        if ($status !== '') {
            $values['status'] = $status;
        }

        $values['manual_note']        = $note;
        $values['is_manual_override'] = 1;

        $oldValues = $this->snapshot($row);
        $this->attendance->saveOverride((int) $row['id'], $values, $now);
        $this->audit->record(
            $userId,
            'attendance_override',
            'attendance_daily',
            (string) $row['id'],
            $oldValues,
            array_merge($oldValues, $values),
            $ipAddress,
            $now,
        );

        return AttendanceOverrideResult::Saved;
    }

    /**
     * Mengunci periode payroll dan seluruh baris kehadiran di dalamnya.
     *
     * Periode yang masih memiliki baris `INCOMPLETE`/`PENDING` hanya boleh
     * dikunci oleh admin yang memaksa dan mengisi catatan tertulis.
     *
     * Aturan bisnis: docs/BUSINESS_RULES.md §5 dan §7.
     *
     * @param PeriodRange $period    periode yang dikunci
     * @param int         $actorId   ID pengguna yang mengunci
     * @param string      $actorRole role pengguna saat ini
     * @param bool        $force     true bila admin memaksa kunci
     * @param string      $note      catatan tertulis untuk kunci paksa
     * @param string|null $ipAddress alamat IP pengguna
     * @param DateTimeImmutable $now waktu penguncian
     *
     * @return PayrollPeriodResult hasil penguncian
     *
     * @throws Throwable bila penyimpanan periode atau audit gagal
     */
    public function lockPeriod(
        PeriodRange $period,
        int $actorId,
        string $actorRole,
        bool $force,
        string $note,
        ?string $ipAddress,
        DateTimeImmutable $now,
    ): PayrollPeriodResult {
        $existing = $this->periods->findByRange($period->start(), $period->end());

        if ($existing !== null && $existing['locked_at'] !== null) {
            return PayrollPeriodResult::AlreadyLocked;
        }

        $note = trim($note);

        if (mb_strlen($note) > self::MAX_NOTE_LENGTH) {
            return PayrollPeriodResult::InvalidNote;
        }

        $pending = $this->attendance->countByStatuses(
            $period->start(),
            $period->end(),
            self::CORRECTION_STATUSES,
        );

        if ($pending > 0) {
            if (! $force) {
                return PayrollPeriodResult::BlockedByPending;
            }

            if ($actorRole !== self::ROLE_ADMIN) {
                return PayrollPeriodResult::Forbidden;
            }

            if ($note === '') {
                return PayrollPeriodResult::NoteRequired;
            }
        }

        $this->db->transBegin();

        try {
            $periodId = $existing === null
                ? $this->periods->create($period->start(), $period->end(), $now)
                : (int) $existing['id'];

            $this->periods->lock($periodId, $actorId, $now);
            $lockedRows = $this->attendance->lockRange($period->start(), $period->end(), $now);

            $this->audit->record(
                $actorId,
                'payroll_lock',
                'payroll_periods',
                (string) $periodId,
                [
                    'locked_at' => $existing['locked_at'] ?? null,
                    'locked_by' => $existing['locked_by'] ?? null,
                ],
                [
                    'period_start' => $period->start(),
                    'period_end'   => $period->end(),
                    'locked_at'    => $now->format(self::DATETIME_FORMAT),
                    'locked_by'    => $actorId,
                    'forced'       => $pending > 0,
                    'note'         => $note === '' ? null : $note,
                    'locked_rows'  => $lockedRows,
                ],
                $ipAddress,
                $now,
            );

            $this->db->transCommit();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        return PayrollPeriodResult::Locked;
    }

    /**
     * Membuka kunci periode payroll; hanya admin yang diizinkan.
     *
     * Aturan bisnis: docs/BUSINESS_RULES.md §5 (membuka kunci hanya oleh admin).
     *
     * @param int         $periodId  ID periode payroll
     * @param int         $actorId   ID pengguna yang membuka kunci
     * @param string      $actorRole role pengguna saat ini
     * @param string|null $ipAddress alamat IP pengguna
     * @param DateTimeImmutable $now waktu pembukaan kunci
     *
     * @return PayrollPeriodResult hasil pembukaan kunci
     *
     * @throws Throwable bila penyimpanan periode atau audit gagal
     */
    public function unlockPeriod(
        int $periodId,
        int $actorId,
        string $actorRole,
        ?string $ipAddress,
        DateTimeImmutable $now,
    ): PayrollPeriodResult {
        if ($actorRole !== self::ROLE_ADMIN) {
            return PayrollPeriodResult::Forbidden;
        }

        $period = $this->periods->findById($periodId);

        if ($period === null) {
            return PayrollPeriodResult::NotFound;
        }

        if ($period['locked_at'] === null) {
            return PayrollPeriodResult::AlreadyUnlocked;
        }

        $start = (string) $period['period_start'];
        $end   = (string) $period['period_end'];

        $this->db->transBegin();

        try {
            $this->periods->unlock($periodId, $now);
            $unlockedRows = $this->attendance->unlockRange($start, $end, $now);

            $this->audit->record(
                $actorId,
                'payroll_unlock',
                'payroll_periods',
                (string) $periodId,
                [
                    'locked_at' => $period['locked_at'],
                    'locked_by' => $period['locked_by'],
                ],
                [
                    'period_start'  => $start,
                    'period_end'    => $end,
                    'locked_at'     => null,
                    'locked_by'     => null,
                    'unlocked_rows' => $unlockedRows,
                ],
                $ipAddress,
                $now,
            );

            $this->db->transCommit();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        return PayrollPeriodResult::Unlocked;
    }

    /**
     * Memeriksa apakah tanggal berada di dalam masa kerja pegawai.
     *
     * @param string      $date       tanggal kerja `Y-m-d`
     * @param string|null $joinDate   tanggal masuk `Y-m-d`, atau null
     * @param string|null $resignDate tanggal keluar `Y-m-d`, atau null
     *
     * @return bool true bila tanggal boleh dihitung untuk pegawai tersebut
     */
    private function isWithinEmployment(string $date, ?string $joinDate, ?string $resignDate): bool
    {
        if ($joinDate !== null && $date < $joinDate) {
            return false;
        }

        return $resignDate === null || $date <= $resignDate;
    }

    /**
     * Memvalidasi tanggal masukan secara ketat.
     *
     * @param string $value tanggal `Y-m-d`
     *
     * @return bool true bila tanggal nyata dan berformat benar
     */
    private function isValidDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, trim($value));

        return $date instanceof DateTimeImmutable && $date->format(self::DATE_FORMAT) === trim($value);
    }

    /**
     * Menormalkan kolom menit dari form override.
     *
     * @param array<string, mixed> $input nilai form mentah
     *
     * @return array<string, int>|null kolom menit yang diisi, atau null bila ada nilai tidak sah
     *
     * Contoh: late_minutes "15" => ['late_minutes' => 15].
     */
    private function normalizeMinutes(array $input): ?array
    {
        $values = [];

        foreach (self::MINUTE_FIELDS as $field) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $raw = trim((string) $input[$field]);

            if ($raw === '') {
                continue;
            }

            if (! ctype_digit($raw)) {
                return null;
            }

            $values[$field] = (int) $raw;
        }

        return $values;
    }

    /**
     * Mengambil snapshot nilai yang dapat diubah override untuk audit log.
     *
     * @param array<string, mixed> $row baris `attendance_daily` lama
     *
     * @return array<string, mixed> nilai lama yang relevan
     */
    private function snapshot(array $row): array
    {
        $snapshot = [
            'status'      => $row['status'] ?? null,
            'manual_note' => $row['manual_note'] ?? null,
        ];

        foreach (self::MINUTE_FIELDS as $field) {
            $snapshot[$field] = (int) ($row[$field] ?? 0);
        }

        return $snapshot;
    }
}
