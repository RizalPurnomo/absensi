<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Attendance\DayContext;
use App\Domain\Attendance\PunchResolver;
use App\Domain\Attendance\PunchWindow;
use App\Domain\Attendance\ShiftSpec;
use App\Repositories\AdmsRepository;
use App\Repositories\EmployeeExceptionRepository;
use App\Repositories\EmployeeRepository;
use App\Repositories\HolidayRepository;
use App\Repositories\ScheduleRepository;
use DateTimeImmutable;

/**
 * Merakit `DayContext` satu pegawai pada satu tanggal kerja dari database.
 *
 * Layer: Service. Jadwal, shift, kalender libur, exception approved, dan tap
 * `raw_logs` dibaca lewat repository lalu diubah menjadi konteks murni yang
 * dipakai `AttendanceCalculator`. Window tap tiga hari berurutan ikut dihitung
 * agar tap shift lintas hari diklaim tanggal kerja yang benar.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 3-5.
 */
final class DayContextBuilder
{
    /** Format penyimpanan tanggal. */
    private const DATE_FORMAT = 'Y-m-d';

    /** Format penyimpanan waktu. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param EmployeeRepository          $employees  akses data pegawai
     * @param ScheduleRepository          $schedules  akses jadwal dan aturan shift
     * @param HolidayRepository           $holidays   akses kalender libur
     * @param EmployeeExceptionRepository $exceptions akses pengajuan exception approved
     * @param AdmsRepository              $logs       akses tap pada `raw_logs`
     * @param PunchResolver               $resolver   penyaring dan pembagi tap ke window
     */
    public function __construct(
        private readonly EmployeeRepository $employees,
        private readonly ScheduleRepository $schedules,
        private readonly HolidayRepository $holidays,
        private readonly EmployeeExceptionRepository $exceptions,
        private readonly AdmsRepository $logs,
        private readonly PunchResolver $resolver,
    ) {
    }

    /**
     * Membangun konteks satu pegawai pada satu tanggal kerja.
     *
     * Pegawai nonaktif atau tanggal di luar `join_date`/`resign_date` tidak
     * dihitung sehingga method ini mengembalikan null dan pemanggil tidak
     * membuat baris `attendance_daily` (BUSINESS_RULES bagian 5).
     *
     * @param int               $employeeId ID pegawai
     * @param DateTimeImmutable $workDate   tanggal kerja; jam akan dinormalkan ke 00:00:00
     *
     * @return DayContext|null konteks siap dihitung, atau null bila pegawai tidak dihitung
     *
     * Contoh: pegawai aktif dengan shift pagi dan dua tap menghasilkan konteks
     * berisi `ShiftSpec` pagi dan dua `DateTimeImmutable`.
     */
    public function build(int $employeeId, DateTimeImmutable $workDate): ?DayContext
    {
        $date     = $workDate->setTime(0, 0, 0);
        $employee = $this->employees->findById($employeeId);

        if ($employee === null || ! $this->isEligible($employee, $date)) {
            return null;
        }

        $dateKey  = $date->format(self::DATE_FORMAT);
        $schedule = $this->scheduleFor($employeeId, $date);
        $windows  = $this->windowsAround($date, $schedule['shifts']);
        $punches  = $this->punchesFor($employeeId, $windows)[$dateKey] ?? [];
        $shift    = $schedule['shifts'][$dateKey] ?? null;
        $isHoliday = $this->isHoliday(
            $dateKey,
            (int) $employee['department_id'],
            $schedule['overrides'],
        );

        if ($shift === null || $isHoliday) {
            return new DayContext($date, $shift, $isHoliday, null, $punches);
        }

        [$fullDay, $effectiveStart, $effectiveEnd] = $this->exceptionFor($employeeId, $date, $shift);

        return new DayContext(
            $date,
            $shift,
            $isHoliday,
            $fullDay,
            $punches,
            $effectiveStart,
            $effectiveEnd,
        );
    }

    /**
     * Memeriksa apakah pegawai masih dihitung pada tanggal tertentu.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 5 (pegawai nonaktif dan tanggal di
     * luar masa kerja tidak dihitung).
     *
     * @param array<string, mixed> $employee baris pegawai
     * @param DateTimeImmutable    $date     tanggal kerja
     *
     * @return bool true bila pegawai aktif dan tanggal berada dalam masa kerja
     */
    private function isEligible(array $employee, DateTimeImmutable $date): bool
    {
        if ((string) $employee['status'] !== 'active') {
            return false;
        }

        $dateKey = $date->format(self::DATE_FORMAT);
        $join    = $this->dateValue($employee['join_date'] ?? null);
        $resign  = $this->dateValue($employee['resign_date'] ?? null);

        if ($join !== null && $join > $dateKey) {
            return false;
        }

        return $resign === null || $resign >= $dateKey;
    }

    /**
     * Mengambil jadwal dan aturan shift untuk tanggal kerja beserta tetangganya.
     *
     * @param int               $employeeId ID pegawai
     * @param DateTimeImmutable $date       tanggal kerja
     *
     * @return array{shifts: array<string, ShiftSpec>, overrides: array<string, bool>}
     *         peta tanggal ke shift dan peta tanggal ke tanda `override_holiday`
     */
    private function scheduleFor(int $employeeId, DateTimeImmutable $date): array
    {
        $rows = $this->schedules->findForCalculation(
            $employeeId,
            $date->modify('-1 day')->format(self::DATE_FORMAT),
            $date->modify('+1 day')->format(self::DATE_FORMAT),
        );

        $shifts    = [];
        $overrides = [];

        foreach ($rows as $row) {
            $key               = (string) $row['work_date'];
            $overrides[$key]   = (int) $row['override_holiday'] === 1;

            if ($row['shift_id'] === null) {
                continue;
            }

            $shifts[$key] = $this->shiftFromRow($row);
        }

        return ['shifts' => $shifts, 'overrides' => $overrides];
    }

    /**
     * Mengubah satu baris jadwal+shift menjadi `ShiftSpec`.
     *
     * @param array<string, mixed> $row baris hasil `ScheduleRepository::findForCalculation()`
     *
     * @return ShiftSpec aturan shift yang siap dipakai domain
     */
    private function shiftFromRow(array $row): ShiftSpec
    {
        return new ShiftSpec(
            id: (int) $row['shift_id'],
            startTime: (string) $row['start_time'],
            endTime: (string) $row['end_time'],
            isOvernight: (int) $row['is_overnight'] === 1,
            checkinOpenBeforeMinutes: (int) $row['checkin_open_before_min'],
            checkoutCloseAfterMinutes: (int) $row['checkout_close_after_min'],
            lateToleranceMinutes: (int) $row['late_tolerance_min'],
            earlyLeaveToleranceMinutes: (int) $row['early_leave_tolerance_min'],
            breakStart: $this->timeValue($row['break_start'] ?? null),
            breakMinutes: (int) $row['break_duration_min'],
            minWorkMinutes: (int) $row['min_work_min'],
            overtimeMinMinutes: (int) $row['overtime_min_min'],
            overtimeStepMinutes: (int) $row['overtime_step_min'],
        );
    }

    /**
     * Membuat window tap tanggal kerja, sehari sebelum, dan sehari sesudah.
     *
     * Tanggal tanpa jadwal shift memakai window hari non-kerja 00:00:00-23:59:59.
     *
     * @param DateTimeImmutable          $date   tanggal kerja
     * @param array<string, ShiftSpec>   $shifts peta tanggal ke shift terjadwal
     *
     * @return array<string, PunchWindow> peta tanggal ke window tap
     */
    private function windowsAround(DateTimeImmutable $date, array $shifts): array
    {
        $windows = [];

        foreach ([-1, 0, 1] as $offset) {
            $day     = $date->modify(sprintf('%+d day', $offset));
            $key     = $day->format(self::DATE_FORMAT);
            $shift   = $shifts[$key] ?? null;
            $windows[$key] = $shift === null
                ? PunchWindow::forDayOff($day)
                : PunchWindow::fromShift($shift, $day);
        }

        return $windows;
    }

    /**
     * Membaca tap pegawai di sekitar tanggal kerja lalu membaginya ke window.
     *
     * @param int                         $employeeId ID pegawai
     * @param array<string, PunchWindow>  $windows    window tanggal kerja dan tetangganya
     *
     * @return array<string, list<DateTimeImmutable>> peta tanggal ke tap sah terurut
     */
    private function punchesFor(int $employeeId, array $windows): array
    {
        $allWindows = array_values($windows);
        $from       = min(array_map(static fn (PunchWindow $w): DateTimeImmutable => $w->windowStart, $allWindows));
        $to         = max(array_map(static fn (PunchWindow $w): DateTimeImmutable => $w->windowEnd, $allWindows));

        $times = $this->logs->findPunchTimes(
            $employeeId,
            $from->format(self::DATETIME_FORMAT),
            $to->format(self::DATETIME_FORMAT),
        );

        $punches = array_map(
            static fn (string $time): DateTimeImmutable => new DateTimeImmutable($time),
            $times,
        );

        return $this->resolver->resolveAcross($punches, $allWindows);
    }

    /**
     * Memeriksa apakah tanggal adalah hari libur yang berlaku bagi pegawai.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 3 butir 2 (jadwal bertanda
     * `override_holiday` tetap dianggap hari kerja).
     *
     * @param string            $dateKey   tanggal kerja `Y-m-d`
     * @param int               $departmentId ID departemen pegawai
     * @param array<string, bool> $overrides peta tanggal ke tanda `override_holiday`
     *
     * @return bool true bila tanggal merah berlaku dan jadwal tidak di-override
     */
    private function isHoliday(string $dateKey, int $departmentId, array $overrides): bool
    {
        if (($overrides[$dateKey] ?? false) === true) {
            return false;
        }

        return $this->holidays->existsForEmployeeOn($dateKey, $departmentId);
    }

    /**
     * Menentukan exception approved yang berlaku dan jam efektifnya.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 5. Exception seharian menang atas
     * exception parsial. Exception parsial yang menutupi awal shift menggeser
     * jam masuk efektif, yang menutupi akhir shift menggeser jam pulang efektif,
     * dan yang hanya berada di tengah shift diabaikan. Bila satu exception
     * parsial menutupi awal sekaligus akhir shift, hari itu diperlakukan sebagai
     * exception seharian.
     *
     * @param int               $employeeId ID pegawai
     * @param DateTimeImmutable $date       tanggal kerja
     * @param ShiftSpec         $shift      shift yang berlaku
     *
     * @return array{0: int|null, 1: DateTimeImmutable|null, 2: DateTimeImmutable|null}
     *         [jenis exception seharian, jam masuk efektif, jam pulang efektif]
     */
    private function exceptionFor(int $employeeId, DateTimeImmutable $date, ShiftSpec $shift): array
    {
        $rows          = $this->exceptions->findApprovedForDate($employeeId, $date->format(self::DATE_FORMAT));
        $fullDay       = null;
        $partials      = [];

        foreach ($rows as $row) {
            $typeId = (int) $row['exception_type_id'];
            $start  = $this->timeValue($row['start_time'] ?? null);
            $end    = $this->timeValue($row['end_time'] ?? null);

            if ($start === null || $end === null) {
                $fullDay ??= $typeId;
                continue;
            }

            $partials[] = ['typeId' => $typeId, 'start' => $start, 'end' => $end];
        }

        if ($fullDay !== null) {
            return [$fullDay, null, null];
        }

        $effectiveStart = null;
        $effectiveEnd   = null;

        foreach ($partials as $partial) {
            [$coversStart, $coversEnd, $exceptionStart, $exceptionEnd] = $this->partialBounds(
                $partial,
                $date,
                $shift,
            );

            if ($coversStart && $coversEnd) {
                return [$partial['typeId'], null, null];
            }

            if ($coversStart) {
                $effectiveStart = $exceptionEnd;
            }

            if ($coversEnd) {
                $effectiveEnd = $exceptionStart;
            }
        }

        return [null, $effectiveStart, $effectiveEnd];
    }

    /**
     * Menghitung batas absolut exception parsial dan sisi shift yang ditutupinya.
     *
     * Untuk shift lintas hari, jam exception sebelum jam masuk digeser ke hari
     * berikutnya agar jatuh di dalam rentang shift.
     *
     * @param array{typeId: int, start: string, end: string} $partial jam exception `HH:MM:SS`
     * @param DateTimeImmutable                              $date    tanggal kerja
     * @param ShiftSpec                                      $shift   shift yang berlaku
     *
     * @return array{0: bool, 1: bool, 2: DateTimeImmutable, 3: DateTimeImmutable}
     *         [menutupi awal shift, menutupi akhir shift, mulai absolut, selesai absolut]
     *
     * Contoh: shift 08:00-16:00 dengan izin 08:00-10:00 => menutupi awal,
     * mulai 08:00, selesai 10:00.
     */
    private function partialBounds(array $partial, DateTimeImmutable $date, ShiftSpec $shift): array
    {
        $exceptionStart = $date->modify($partial['start']);
        $exceptionEnd   = $date->modify($partial['end']);

        if ($shift->isOvernight && $exceptionStart < $shift->startOn($date)) {
            $exceptionStart = $exceptionStart->modify('+1 day');
            $exceptionEnd   = $exceptionEnd->modify('+1 day');
        }

        return [
            $exceptionStart <= $shift->startOn($date),
            $exceptionEnd >= $shift->endOn($date),
            $exceptionStart,
            $exceptionEnd,
        ];
    }

    /**
     * Mengambil nilai tanggal `Y-m-d` dari baris database bila ada.
     *
     * @param mixed $value nilai kolom DATE
     *
     * @return string|null tanggal `Y-m-d`, atau null bila kosong
     */
    private function dateValue(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Mengambil nilai jam `HH:MM:SS` dari baris database bila ada.
     *
     * @param mixed $value nilai kolom TIME
     *
     * @return string|null jam `HH:MM:SS`, atau null bila kosong
     */
    private function timeValue(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
