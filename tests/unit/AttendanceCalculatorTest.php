<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Attendance\AttendanceCalculator;
use App\Domain\Attendance\AttendanceStatus;
use App\Domain\Attendance\DayContext;
use App\Domain\Attendance\LateMode;
use App\Domain\Attendance\Policy;
use App\Domain\Attendance\PunchResolver;
use App\Domain\Attendance\PunchWindow;
use App\Domain\Attendance\ShiftSpec;
use CodeIgniter\Test\CIUnitTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Menguji `AttendanceCalculator` terhadap 16 kasus BUSINESS_RULES bagian 6.
 *
 * Shift pagi acuan: 08:00-16:00, toleransi terlambat 10 menit, toleransi pulang
 * cepat 0, istirahat 12:00 selama 60 menit, lembur minimal 30 dengan step 30,
 * `min_work_min` 0, mode `from_start`, `alpha_grace_minutes` 120, dedup 5 menit.
 * "Sekarang" adalah hari berikutnya pukul 09:00 kecuali disebut lain.
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 3-4 dan 6.
 *
 * @phpstan-type CaseSpec array{
 *     shift: 'pagi'|'malam'|null,
 *     workDate: string,
 *     isHoliday: bool,
 *     exceptionTypeId: int|null,
 *     taps: list<string>,
 *     now: string,
 *     lateMode: LateMode,
 *     expected: array{status: AttendanceStatus, late: int, early: int, work: int, overtime: int, exceptionTypeId: int|null}
 * }
 *
 * @internal
 */
final class AttendanceCalculatorTest extends CIUnitTestCase
{
    /**
     * Memastikan seluruh kolom hasil sama persis dengan tabel BUSINESS_RULES bagian 6.
     *
     * @param CaseSpec $case satu baris kasus uji
     */
    #[DataProvider('attendanceCases')]
    public function testMatchesBusinessRulesSectionSix(array $case): void
    {
        $policy = new Policy(lateMode: $case['lateMode'], punchDedupeMinutes: 5);
        $result = (new AttendanceCalculator($policy))->calculate(
            $this->contextFor($case),
            new DateTimeImmutable($case['now']),
        );

        $this->assertSame($case['expected']['status'], $result->status);
        $this->assertSame($case['expected']['late'], $result->lateMinutes);
        $this->assertSame($case['expected']['early'], $result->earlyLeaveMinutes);
        $this->assertSame($case['expected']['work'], $result->workMinutes);
        $this->assertSame($case['expected']['overtime'], $result->overtimeMinutes);
        $this->assertSame($case['expected']['exceptionTypeId'], $result->exceptionTypeId);
    }

    /**
     * Menyediakan 16 kasus tabel BUSINESS_RULES bagian 6.
     *
     * @return iterable<string, array{0: CaseSpec}> kasus uji bernama
     */
    public static function attendanceCases(): iterable
    {
        yield '1 tepat waktu, lembur di bawah minimum' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => ['2026-12-07 07:55:00', '2026-12-07 16:05:00'], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Present, 'late' => 0, 'early' => 0, 'work' => 420, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '2 dalam toleransi' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => ['2026-12-07 08:08:00', '2026-12-07 16:00:00'], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Present, 'late' => 0, 'early' => 0, 'work' => 420, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '3 terlambat' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => ['2026-12-07 08:25:00', '2026-12-07 16:00:00'], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Present, 'late' => 25, 'early' => 0, 'work' => 395, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '4 pulang cepat' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => ['2026-12-07 08:00:00', '2026-12-07 15:30:00'], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Present, 'late' => 0, 'early' => 30, 'work' => 390, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '5 terlambat dan pulang cepat' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => ['2026-12-07 08:30:00', '2026-12-07 15:45:00'], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Present, 'late' => 30, 'early' => 15, 'work' => 375, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '6 lembur dibulatkan ke bawah' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => ['2026-12-07 07:50:00', '2026-12-07 18:10:00'], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Present, 'late' => 0, 'early' => 0, 'work' => 420, 'overtime' => 120, 'exceptionTypeId' => null],
        ]];
        yield '7 hanya satu tap' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => ['2026-12-07 08:02:00'], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Incomplete, 'late' => 0, 'early' => 0, 'work' => 0, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '8 tanpa tap, hari berikutnya' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => [], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Absent, 'late' => 0, 'early' => 0, 'work' => 0, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '9 tanpa tap, hari yang sama pukul 17:00' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => [], 'now' => '2026-12-07 17:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Pending, 'late' => 0, 'early' => 0, 'work' => 0, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '10 sakit disetujui seharian' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => 1,
            'taps' => [], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Exception, 'late' => 0, 'early' => 0, 'work' => 0, 'overtime' => 0, 'exceptionTypeId' => 1],
        ]];
        yield '11 minggu tanpa jadwal, dua tap' => [[
            'shift' => null, 'workDate' => '2026-12-06', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => ['2026-12-06 09:00:00', '2026-12-06 13:00:00'], 'now' => '2026-12-07 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::DayOff, 'late' => 0, 'early' => 0, 'work' => 240, 'overtime' => 240, 'exceptionTypeId' => null],
        ]];
        yield '12 tanggal merah dengan jadwal, tanpa tap' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => true, 'exceptionTypeId' => null,
            'taps' => [], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Holiday, 'late' => 0, 'early' => 0, 'work' => 0, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '13 cuti melewati tanggal merah, rabu libur' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-09', 'isHoliday' => true, 'exceptionTypeId' => 3,
            'taps' => [], 'now' => '2026-12-10 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Holiday, 'late' => 0, 'early' => 0, 'work' => 0, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '14 mode excess_only' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => ['2026-12-07 08:25:00', '2026-12-07 16:00:00'], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::ExcessOnly,
            'expected' => ['status' => AttendanceStatus::Present, 'late' => 15, 'early' => 0, 'work' => 395, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '15 tap 08:03 dibuang oleh dedup' => [[
            'shift' => 'pagi', 'workDate' => '2026-12-07', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => ['2026-12-07 08:00:00', '2026-12-07 08:03:00', '2026-12-07 16:00:00'], 'now' => '2026-12-08 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Present, 'late' => 0, 'early' => 0, 'work' => 420, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
        yield '16 shift malam lintas hari' => [[
            'shift' => 'malam', 'workDate' => '2026-12-04', 'isHoliday' => false, 'exceptionTypeId' => null,
            'taps' => ['2026-12-04 21:50:00', '2026-12-05 06:10:00'], 'now' => '2026-12-05 09:00',
            'lateMode' => LateMode::FromStart,
            'expected' => ['status' => AttendanceStatus::Present, 'late' => 0, 'early' => 0, 'work' => 480, 'overtime' => 0, 'exceptionTypeId' => null],
        ]];
    }

    /**
     * Memastikan dedup menghasilkan jumlah tap, `first_in`, dan `last_out` yang benar.
     */
    public function testDedupedPunchesSetFirstInLastOutAndCount(): void
    {
        $result = $this->calculate(
            ['2026-12-07 08:00:00', '2026-12-07 08:03:00', '2026-12-07 16:00:00'],
            '2026-12-08 09:00',
        );

        $this->assertSame(2, $result->punchCount);
        $this->assertSame('2026-12-07 08:00:00', $result->firstIn?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 16:00:00', $result->lastOut?->format('Y-m-d H:i:s'));
    }

    /**
     * Memastikan batas alpha tepat pada jam pulang + grace masih PENDING.
     */
    public function testPendingAtExactAlphaCutoff(): void
    {
        $atCutoff   = $this->calculate([], '2026-12-07 18:00');
        $afterCutoff = $this->calculate([], '2026-12-07 18:01');

        $this->assertSame(AttendanceStatus::Pending, $atCutoff->status);
        $this->assertSame(AttendanceStatus::Absent, $afterCutoff->status);
    }

    /**
     * Memastikan durasi kerja di bawah `min_work_min` mengubah status menjadi ALPHA.
     */
    public function testWorkBelowMinimumBecomesAbsent(): void
    {
        $context = new DayContext(
            new DateTimeImmutable('2026-12-07'),
            $this->pagiShift(minWorkMinutes: 400),
            false,
            null,
            [
                new DateTimeImmutable('2026-12-07 08:00:00'),
                new DateTimeImmutable('2026-12-07 14:00:00'),
            ],
        );

        $result = (new AttendanceCalculator(new Policy()))->calculate(
            $context,
            new DateTimeImmutable('2026-12-08 09:00'),
        );

        $this->assertSame(AttendanceStatus::Absent, $result->status);
        $this->assertSame(300, $result->workMinutes);
    }

    /**
     * Memastikan `single_punch_as_absent` mengubah satu tap menjadi ALPHA.
     */
    public function testSinglePunchCanBeTreatedAsAbsent(): void
    {
        $context = new DayContext(
            new DateTimeImmutable('2026-12-07'),
            $this->pagiShift(),
            false,
            null,
            [new DateTimeImmutable('2026-12-07 08:02:00')],
        );

        $result = (new AttendanceCalculator(new Policy(singlePunchAsAbsent: true)))->calculate(
            $context,
            new DateTimeImmutable('2026-12-08 09:00'),
        );

        $this->assertSame(AttendanceStatus::Absent, $result->status);
        $this->assertSame(0, $result->workMinutes);
    }

    /**
     * Memastikan hari off dengan satu tap tetap OFF dan menyimpan tap masuk.
     */
    public function testOffDayWithSinglePunchKeepsPunch(): void
    {
        $context = new DayContext(
            new DateTimeImmutable('2026-12-06'),
            null,
            false,
            null,
            [new DateTimeImmutable('2026-12-06 09:00:00')],
        );

        $result = (new AttendanceCalculator(new Policy()))->calculate(
            $context,
            new DateTimeImmutable('2026-12-07 09:00'),
        );

        $this->assertSame(AttendanceStatus::DayOff, $result->status);
        $this->assertSame(1, $result->punchCount);
        $this->assertSame('2026-12-06 09:00:00', $result->firstIn?->format('Y-m-d H:i:s'));
        $this->assertSame(0, $result->workMinutes);
    }

    /**
     * Memastikan jam efektif dari exception parsial dipakai untuk perhitungan.
     */
    public function testPartialExceptionUsesEffectiveStartAndEnd(): void
    {
        $context = new DayContext(
            new DateTimeImmutable('2026-12-07'),
            $this->pagiShift(),
            false,
            null,
            [
                new DateTimeImmutable('2026-12-07 09:00:00'),
                new DateTimeImmutable('2026-12-07 16:00:00'),
            ],
            new DateTimeImmutable('2026-12-07 09:00:00'),
            new DateTimeImmutable('2026-12-07 16:00:00'),
        );

        $result = (new AttendanceCalculator(new Policy()))->calculate(
            $context,
            new DateTimeImmutable('2026-12-08 09:00'),
        );

        $this->assertSame(AttendanceStatus::Present, $result->status);
        $this->assertSame(0, $result->lateMinutes);
        $this->assertSame(360, $result->workMinutes);
    }

    /**
     * Menghitung konteks hari kerja standar untuk tes tambahan.
     *
     * @param list<string> $taps tap `Y-m-d H:i:s`
     * @param string       $now  waktu sekarang `Y-m-d H:i`
     *
     * @return \App\Domain\Attendance\DayResult hasil kalkulasi
     */
    private function calculate(array $taps, string $now): \App\Domain\Attendance\DayResult
    {
        $workDate = new DateTimeImmutable('2026-12-07');
        $shift    = $this->pagiShift();
        $window   = PunchWindow::fromShift($shift, $workDate);
        $punches  = array_map(
            static fn (string $tap): DateTimeImmutable => new DateTimeImmutable($tap),
            $taps,
        );
        $groups = (new PunchResolver(new Policy(punchDedupeMinutes: 5)))->resolveAcross($punches, [$window]);

        $context = new DayContext(
            $workDate,
            $shift,
            false,
            null,
            $groups['2026-12-07'] ?? [],
        );

        return (new AttendanceCalculator(new Policy(punchDedupeMinutes: 5)))->calculate(
            $context,
            new DateTimeImmutable($now),
        );
    }

    /**
     * Merakit `DayContext` dari satu baris kasus, termasuk dedup lewat PunchResolver.
     *
     * @param CaseSpec $case satu baris kasus uji
     *
     * @return DayContext konteks siap dihitung
     */
    private function contextFor(array $case): DayContext
    {
        $workDate = new DateTimeImmutable($case['workDate']);
        $shift    = $this->shiftFor($case['shift']);
        $window   = $shift === null
            ? PunchWindow::forDayOff($workDate)
            : PunchWindow::fromShift($shift, $workDate);
        $taps     = array_map(
            static fn (string $tap): DateTimeImmutable => new DateTimeImmutable($tap),
            $case['taps'],
        );
        $groups = (new PunchResolver(new Policy(punchDedupeMinutes: 5)))->resolveAcross($taps, [$window]);

        return new DayContext(
            $workDate,
            $shift,
            $case['isHoliday'],
            $case['exceptionTypeId'],
            $groups[$case['workDate']] ?? [],
        );
    }

    /**
     * Memilih shift acuan berdasarkan kunci kasus.
     *
     * @param 'pagi'|'malam'|null $key kunci shift
     *
     * @return ShiftSpec|null shift siap pakai, atau null untuk hari off
     */
    private function shiftFor(?string $key): ?ShiftSpec
    {
        return match ($key) {
            'pagi'  => $this->pagiShift(),
            'malam' => $this->nightShift(),
            default => null,
        };
    }

    /**
     * Menyusun shift pagi acuan BUSINESS_RULES bagian 6.
     *
     * @param int $minWorkMinutes durasi kerja minimum agar dianggap hadir
     *
     * @return ShiftSpec shift pagi 08:00-16:00 dengan istirahat 60 menit
     */
    private function pagiShift(int $minWorkMinutes = 0): ShiftSpec
    {
        return new ShiftSpec(
            id: 1,
            startTime: '08:00:00',
            endTime: '16:00:00',
            isOvernight: false,
            checkinOpenBeforeMinutes: 180,
            checkoutCloseAfterMinutes: 360,
            lateToleranceMinutes: 10,
            earlyLeaveToleranceMinutes: 0,
            breakStart: '12:00:00',
            breakMinutes: 60,
            minWorkMinutes: $minWorkMinutes,
            overtimeMinMinutes: 30,
            overtimeStepMinutes: 30,
        );
    }

    /**
     * Menyusun shift malam lintas hari untuk kasus nomor 16.
     *
     * @return ShiftSpec shift malam 22:00-06:00 tanpa istirahat
     */
    private function nightShift(): ShiftSpec
    {
        return new ShiftSpec(
            id: 2,
            startTime: '22:00:00',
            endTime: '06:00:00',
            isOvernight: true,
            checkinOpenBeforeMinutes: 60,
            checkoutCloseAfterMinutes: 120,
            lateToleranceMinutes: 10,
            earlyLeaveToleranceMinutes: 0,
            breakStart: null,
            breakMinutes: 0,
            minWorkMinutes: 0,
            overtimeMinMinutes: 30,
            overtimeStepMinutes: 30,
        );
    }
}
