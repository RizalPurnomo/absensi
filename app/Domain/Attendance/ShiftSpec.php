<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Salinan baca-saja aturan satu shift yang dipakai kalkulasi kehadiran.
 *
 * Layer: Domain. Semua jam disimpan sebagai teks `HH:MM:SS`; method `*On()`
 * mengubahnya menjadi waktu absolut pada tanggal kerja tertentu. Kelas ini
 * tidak membaca database sehingga dapat dites tanpa CodeIgniter.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 4.1 dan 4.4.
 */
final readonly class ShiftSpec
{
    /**
     * @param int         $id                         ID shift asal
     * @param string      $startTime                  jam masuk resmi `HH:MM:SS`
     * @param string      $endTime                    jam pulang resmi `HH:MM:SS`
     * @param bool        $isOvernight                true bila jam pulang jatuh pada hari berikutnya
     * @param int         $checkinOpenBeforeMinutes   menit sebelum jam masuk saat window tap dibuka
     * @param int         $checkoutCloseAfterMinutes  menit setelah jam pulang saat window tap ditutup
     * @param int         $lateToleranceMinutes       toleransi keterlambatan dalam menit
     * @param int         $earlyLeaveToleranceMinutes toleransi pulang cepat dalam menit
     * @param string|null $breakStart                 jam mulai istirahat `HH:MM:SS`, atau null bila tanpa istirahat
     * @param int         $breakMinutes               durasi istirahat dalam menit
     * @param int         $minWorkMinutes             durasi kerja minimum agar dianggap HADIR
     * @param int         $overtimeMinMinutes         menit minimum lembur hari kerja
     * @param int         $overtimeStepMinutes        kelipatan pembulatan lembur hari kerja
     */
    public function __construct(
        public int $id,
        public string $startTime,
        public string $endTime,
        public bool $isOvernight,
        public int $checkinOpenBeforeMinutes,
        public int $checkoutCloseAfterMinutes,
        public int $lateToleranceMinutes,
        public int $earlyLeaveToleranceMinutes,
        public ?string $breakStart,
        public int $breakMinutes,
        public int $minWorkMinutes,
        public int $overtimeMinMinutes,
        public int $overtimeStepMinutes,
    ) {
    }

    /**
     * Jam masuk resmi pada tanggal kerja tertentu.
     *
     * @param DateTimeImmutable $workDate tanggal kerja (jam 00:00:00)
     *
     * @return DateTimeImmutable jam masuk absolut
     *
     * Contoh: tanggal 2026-12-07 dengan `startTime` 08:00:00 => 2026-12-07 08:00:00.
     */
    public function startOn(DateTimeImmutable $workDate): DateTimeImmutable
    {
        return $workDate->modify($this->startTime);
    }

    /**
     * Jam pulang resmi pada tanggal kerja tertentu.
     *
     * Untuk shift lintas hari, jam pulang jatuh satu hari setelah tanggal kerja.
     *
     * @param DateTimeImmutable $workDate tanggal kerja (jam 00:00:00)
     *
     * @return DateTimeImmutable jam pulang absolut
     *
     * Contoh: shift 22:00-06:00 lintas hari pada 2026-12-07 => 2026-12-08 06:00:00.
     */
    public function endOn(DateTimeImmutable $workDate): DateTimeImmutable
    {
        $end = $workDate->modify($this->endTime);

        return $this->isOvernight ? $end->modify('+1 day') : $end;
    }

    /**
     * Window tap milik satu tanggal kerja.
     *
     * Window dibuka beberapa menit sebelum jam masuk dan ditutup beberapa menit
     * setelah jam pulang; tap di luar rentang ini tidak dihitung.
     *
     * @param DateTimeImmutable $workDate tanggal kerja (jam 00:00:00)
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable} [awal, akhir] window
     *
     * Contoh: jadwal 08:00-16:00, buka 180, tutup 360 => window 05:00-22:00.
     */
    public function windowOn(DateTimeImmutable $workDate): array
    {
        return [
            $this->startOn($workDate)->modify(sprintf('-%d minutes', $this->checkinOpenBeforeMinutes)),
            $this->endOn($workDate)->modify(sprintf('+%d minutes', $this->checkoutCloseAfterMinutes)),
        ];
    }

    /**
     * Jendela istirahat pada tanggal kerja tertentu.
     *
     * Untuk shift lintas hari, jam istirahat setelah tengah malam digeser ke
     * hari berikutnya agar tetap berada di dalam rentang shift.
     *
     * @param DateTimeImmutable $workDate tanggal kerja (jam 00:00:00)
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}|null [mulai, selesai], atau null bila tanpa istirahat
     *
     * Contoh: shift 22:00-06:00 dengan istirahat 02:00 selama 30 menit =>
     * [2026-12-08 02:00:00, 2026-12-08 02:30:00].
     */
    public function breakWindowOn(DateTimeImmutable $workDate): ?array
    {
        if ($this->breakStart === null || $this->breakMinutes <= 0) {
            return null;
        }

        $from = $workDate->modify($this->breakStart);

        if ($this->isOvernight && $from < $this->startOn($workDate)) {
            $from = $from->modify('+1 day');
        }

        return [$from, $from->modify(sprintf('+%d minutes', $this->breakMinutes))];
    }
}
