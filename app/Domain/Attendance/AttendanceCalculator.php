<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Mesin kalkulasi kehadiran satu hari: status, menit terlambat, pulang cepat,
 * durasi kerja efektif, dan lembur.
 *
 * Layer: Domain (PHP murni, tanpa database). Waktu "sekarang" selalu
 * disuntikkan agar perilaku dapat dites. Urutan prioritas status mengikuti
 * BUSINESS_RULES bagian 3 dan perhitungan angka mengikuti bagian 4.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 3-4.
 */
final class AttendanceCalculator
{
    /**
     * @param Policy $policy kebijakan global (mode terlambat, toleransi alpha, pembulatan lembur libur)
     */
    public function __construct(private readonly Policy $policy)
    {
    }

    /**
     * Menghitung hasil satu hari berdasarkan urutan prioritas BUSINESS_RULES bagian 3.
     *
     * Libur/off berada di atas exception supaya cuti yang melewati tanggal merah
     * tidak memotong jatah cuti.
     *
     * @param DayContext        $context konteks hari (jadwal, libur, exception, tap)
     * @param DateTimeImmutable $now     waktu sekarang, untuk membedakan PENDING dan ALPHA
     *
     * @return DayResult hasil kalkulasi siap dipetakan ke `attendance_daily`
     *
     * Contoh: hari kerja tanpa tap dan `now` melewati jam pulang + grace => ALPHA.
     */
    public function calculate(DayContext $context, DateTimeImmutable $now): DayResult
    {
        $shift = $context->shift;

        if ($shift === null || $context->isHoliday) {
            return $this->calculateNonWorkDay($context);
        }

        if ($context->fullDayExceptionTypeId !== null) {
            return new DayResult(
                AttendanceStatus::Exception,
                punchCount: count($context->punches),
                exceptionTypeId: $context->fullDayExceptionTypeId,
            );
        }

        return $this->calculateWorkday($context, $shift, $now);
    }

    /**
     * Menghitung hari off/libur; status tetap OFF/LIBUR walau ada tap.
     *
     * Bila terdapat minimal dua tap, menit kerja dan lembur hari libur dihitung
     * tanpa potongan istirahat (BUSINESS_RULES bagian 4.6).
     *
     * @param DayContext $context konteks hari non-kerja
     *
     * @return DayResult hasil dengan status OFF atau LIBUR
     */
    private function calculateNonWorkDay(DayContext $context): DayResult
    {
        $status = $context->isHoliday ? AttendanceStatus::Holiday : AttendanceStatus::DayOff;
        $count  = count($context->punches);

        if ($count < 2) {
            return new DayResult(
                $status,
                firstIn: $context->punches[0] ?? null,
                punchCount: $count,
            );
        }

        $in      = $context->punches[0];
        $out     = $context->punches[$count - 1];
        $worked  = Minutes::between($in, $out);

        return new DayResult(
            $status,
            $in,
            $out,
            $count,
            workMinutes: $worked,
            overtimeMinutes: $this->floorToStep(
                $worked,
                $this->policy->offDayOvertimeMinMinutes,
                $this->policy->offDayOvertimeStepMinutes,
            ),
        );
    }

    /**
     * Menghitung hari kerja terjadwal tanpa exception seharian.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 3 butir 4 dan bagian 4.2-4.5.
     *
     * @param DayContext        $context konteks hari kerja
     * @param ShiftSpec         $shift   shift yang berlaku
     * @param DateTimeImmutable $now     waktu sekarang
     *
     * @return DayResult hasil dengan status PENDING, ALPHA, INCOMPLETE, atau HADIR
     */
    private function calculateWorkday(DayContext $context, ShiftSpec $shift, DateTimeImmutable $now): DayResult
    {
        $start = $context->effectiveStart ?? $shift->startOn($context->workDate);
        $end   = $context->effectiveEnd ?? $shift->endOn($context->workDate);
        $count = count($context->punches);

        if ($count === 0) {
            return new DayResult($this->statusWithoutPunch($end, $now));
        }

        if ($count === 1) {
            return new DayResult(
                $this->policy->singlePunchAsAbsent ? AttendanceStatus::Absent : AttendanceStatus::Incomplete,
                firstIn: $context->punches[0],
                punchCount: 1,
            );
        }

        $in          = $context->punches[0];
        $out         = $context->punches[$count - 1];
        $workMinutes = $this->workMinutes($shift, $context->workDate, $start, $end, $in, $out);

        return new DayResult(
            status: $workMinutes < $shift->minWorkMinutes ? AttendanceStatus::Absent : AttendanceStatus::Present,
            firstIn: $in,
            lastOut: $out,
            punchCount: $count,
            lateMinutes: $this->lateMinutes($start, $in, $shift),
            earlyLeaveMinutes: $this->earlyLeaveMinutes($end, $out, $shift),
            workMinutes: $workMinutes,
            overtimeMinutes: $this->floorToStep(
                max(0, Minutes::between($end, $out)),
                $shift->overtimeMinMinutes,
                $shift->overtimeStepMinutes,
            ),
        );
    }

    /**
     * Menentukan status hari tanpa tap sama sekali: PENDING atau ALPHA.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 3 butir 4 (batas = jam pulang +
     * `alpha_grace_minutes`, tepat pada batas masih PENDING).
     *
     * @param DateTimeImmutable $shiftEnd jam pulang efektif
     * @param DateTimeImmutable $now      waktu sekarang
     *
     * @return AttendanceStatus PENDING bila belum melewati batas, selain itu ALPHA
     */
    private function statusWithoutPunch(DateTimeImmutable $shiftEnd, DateTimeImmutable $now): AttendanceStatus
    {
        $cutoff = $shiftEnd->modify(sprintf('+%d minutes', $this->policy->alphaGraceMinutes));

        return $now > $cutoff ? AttendanceStatus::Absent : AttendanceStatus::Pending;
    }

    /**
     * Menghitung menit keterlambatan pegawai pada satu hari kerja.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 4.2 (toleransi dan mode hitung terlambat).
     *
     * @param DateTimeImmutable $start jam masuk efektif (sudah memperhitungkan izin parsial)
     * @param DateTimeImmutable $in    tap masuk pertama
     * @param ShiftSpec         $shift shift yang berlaku
     *
     * @return int menit terlambat (0 jika tepat waktu atau dalam toleransi)
     *
     * Contoh: masuk 08:25, jam masuk 08:00, toleransi 10, mode from_start => 25.
     */
    private function lateMinutes(DateTimeImmutable $start, DateTimeImmutable $in, ShiftSpec $shift): int
    {
        $raw = max(0, Minutes::between($start, $in));

        return match (true) {
            $raw <= $shift->lateToleranceMinutes => 0,
            $this->policy->lateMode === LateMode::ExcessOnly => $raw - $shift->lateToleranceMinutes,
            default => $raw,
        };
    }

    /**
     * Menghitung menit pulang lebih awal dari jam pulang efektif.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 4.3.
     *
     * @param DateTimeImmutable $end jam pulang efektif
     * @param DateTimeImmutable $out tap pulang terakhir
     * @param ShiftSpec         $shift shift yang berlaku
     *
     * @return int menit pulang cepat (0 jika masih dalam toleransi)
     *
     * Contoh: pulang 15:30, jam pulang 16:00, toleransi 0 => 30.
     */
    private function earlyLeaveMinutes(DateTimeImmutable $end, DateTimeImmutable $out, ShiftSpec $shift): int
    {
        $raw = max(0, Minutes::between($out, $end));

        return $raw > $shift->earlyLeaveToleranceMinutes ? $raw : 0;
    }

    /**
     * Menghitung durasi kerja efektif: dipotong ke jam jadwal, dikurangi irisan istirahat.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 4.4. Datang lebih awal atau pulang
     * lebih lambat tidak menambah durasi reguler. Tap masuk yang masih berada
     * dalam toleransi keterlambatan dianggap masuk tepat waktu sehingga durasi
     * reguler tidak berkurang (kasus uji bagian 6 nomor 2).
     *
     * @param ShiftSpec         $shift    shift yang berlaku
     * @param DateTimeImmutable $workDate tanggal kerja (untuk jendela istirahat)
     * @param DateTimeImmutable $start    jam masuk efektif
     * @param DateTimeImmutable $end      jam pulang efektif
     * @param DateTimeImmutable $in       tap masuk pertama
     * @param DateTimeImmutable $out      tap pulang terakhir
     *
     * @return int menit kerja efektif (tidak pernah negatif)
     *
     * Contoh: 07:55-16:05, jadwal 08:00-16:00, istirahat 60 menit => 420.
     */
    private function workMinutes(
        ShiftSpec $shift,
        DateTimeImmutable $workDate,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        DateTimeImmutable $in,
        DateTimeImmutable $out,
    ): int {
        $from  = $this->workStart($start, $in, $shift);
        $to    = min($out, $end);
        $gross = max(0, Minutes::between($from, $to));

        return max(0, $gross - $this->breakOverlapMinutes($shift, $workDate, $from, $to));
    }

    /**
     * Menentukan awal durasi kerja reguler dari jam masuk efektif dan tap pertama.
     *
     * Tap yang terlambat melebihi toleransi memotong durasi mulai dari waktu tap;
     * tap dalam toleransi dianggap tepat waktu sehingga durasi mulai dari jam
     * masuk efektif.
     *
     * @param DateTimeImmutable $start jam masuk efektif
     * @param DateTimeImmutable $in    tap masuk pertama
     * @param ShiftSpec         $shift shift yang berlaku
     *
     * @return DateTimeImmutable awal perhitungan durasi kerja
     *
     * Contoh: masuk 08:08 dengan toleransi 10 => 08:00; masuk 08:25 => 08:25.
     */
    private function workStart(DateTimeImmutable $start, DateTimeImmutable $in, ShiftSpec $shift): DateTimeImmutable
    {
        $rawLate = Minutes::between($start, $in);

        return $rawLate <= $shift->lateToleranceMinutes ? $start : max($in, $start);
    }

    /**
     * Menghitung irisan menit antara rentang kerja dan jendela istirahat shift.
     *
     * @param ShiftSpec         $shift    shift yang berlaku
     * @param DateTimeImmutable $workDate tanggal kerja
     * @param DateTimeImmutable $from     awal rentang kerja
     * @param DateTimeImmutable $to       akhir rentang kerja
     *
     * @return int menit istirahat di dalam rentang kerja (0 bila tanpa istirahat)
     */
    private function breakOverlapMinutes(
        ShiftSpec $shift,
        DateTimeImmutable $workDate,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
    ): int {
        $break = $shift->breakWindowOn($workDate);

        if ($break === null) {
            return 0;
        }

        [$breakStart, $breakEnd] = $break;

        return max(0, Minutes::between(max($from, $breakStart), min($to, $breakEnd)));
    }

    /**
     * Membulatkan menit ke bawah ke kelipatan step, dengan ambang minimum.
     *
     * Aturan bisnis: BUSINESS_RULES bagian 4.5 dan 4.6.
     *
     * @param int $minutes menit mentah
     * @param int $minimum di bawah nilai ini hasilnya 0
     * @param int $step    kelipatan pembulatan; 0 berarti tanpa pembulatan
     *
     * @return int menit hasil pembulatan
     *
     * Contoh: 130 menit, minimum 30, step 30 => 120; 20 menit => 0.
     */
    private function floorToStep(int $minutes, int $minimum, int $step): int
    {
        if ($minutes < $minimum) {
            return 0;
        }

        return $step > 0 ? intdiv($minutes, $step) * $step : $minutes;
    }
}
