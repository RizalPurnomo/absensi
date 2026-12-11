<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Schedule\PatternCycle;
use App\Domain\Schedule\PatternGenerationSummary;
use App\Repositories\SchedulePatternRepository;
use App\Repositories\ScheduleRepository;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Generator jadwal harian dari pola mingguan/rotasi.
 *
 * Layer: Service. Menghitung tanggal efektif pola (dipotong masa kerja
 * pegawai), memetakan indeks hari ke shift, lalu menulis `schedules` dengan
 * `source = pattern`. Baris manual/import tidak pernah ditimpa. Hanya sel yang
 * benar-benar berubah yang ditulis dan diantrikan hitung ulang.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-2, docs/BUSINESS_RULES.md bagian 5, dan
 * docs/TASKS.md T-015.
 */
final class ScheduleGenerator
{
    /** Format tanggal penyimpanan/keluaran. */
    private const DATE_FORMAT = 'Y-m-d';

    /** Format penyimpanan kolom DATETIME. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** Sumber jadwal yang ditulis generator. */
    private const SOURCE_PATTERN = 'pattern';

    /** Sumber jadwal yang tidak boleh ditimpa generator. */
    private const PROTECTED_SOURCES = ['manual', 'import'];

    /**
     * @param SchedulePatternRepository $patterns    akses pola dan komposisi hari
     * @param ScheduleRepository        $schedules   akses jadwal harian
     * @param CalculationService        $calculation pengantre hitung ulang kehadiran
     */
    public function __construct(
        private readonly SchedulePatternRepository $patterns,
        private readonly ScheduleRepository $schedules,
        private readonly CalculationService $calculation,
    ) {
    }

    /**
     * Membuat/memperbarui jadwal pada rentang tanggal dari pola yang berlaku.
     *
     * Pegawai nonaktif atau tanggal di luar masa kerja dilewati. Pola mingguan
     * memakai indeks 0 = Senin; pola rotasi memakai selisih hari modulo siklus.
     *
     * @param DateTimeImmutable $from         tanggal awal (inklusif)
     * @param DateTimeImmutable $to           tanggal akhir (inklusif)
     * @param DateTimeImmutable $now          waktu penulisan dan antrian
     * @param int|null          $patternId    ID pola tertentu, atau null untuk semua
     * @param int|null          $departmentId ID departemen, atau null untuk semua
     * @param int|null          $employeeId   ID pegawai tertentu, atau null untuk semua
     *
     * @return PatternGenerationSummary ringkasan jumlah jadwal dan antrian
     *
     * Contoh: rotasi 3 hari mulai Senin 2026-12-07 untuk 2026-12-07 s.d.
     * 2026-12-09 menghasilkan shift indeks 0, 1, dan 2.
     */
    public function generateRange(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        DateTimeImmutable $now,
        ?int $patternId = null,
        ?int $departmentId = null,
        ?int $employeeId = null,
    ): PatternGenerationSummary {
        if ($from > $to) {
            return PatternGenerationSummary::empty();
        }

        $fromDate = $from->format(self::DATE_FORMAT);
        $toDate   = $to->format(self::DATE_FORMAT);
        $patterns = $this->patterns->findForGeneration(
            $fromDate,
            $toDate,
            $patternId,
            $departmentId,
            $employeeId,
        );

        if ($patterns === []) {
            return PatternGenerationSummary::empty();
        }

        $patternIds = array_map(
            static fn (array $pattern): int => (int) $pattern['id'],
            $patterns,
        );
        $dayMaps     = $this->patterns->findDayMaps($patternIds);
        $employeeIds = array_values(array_unique(array_map(
            static fn (array $pattern): int => (int) $pattern['employee_id'],
            $patterns,
        )));
        $existing = $this->mapExistingSchedules($employeeIds, $fromDate, $toDate);

        $timestamp = $now->format(self::DATETIME_FORMAT);
        $rows      = [];
        $pairs     = [];
        $inserted  = 0;
        $updated   = 0;
        $skipped   = 0;

        foreach ($patterns as $pattern) {
            $patternId    = (int) $pattern['id'];
            $employeeId   = (int) $pattern['employee_id'];
            $cycleDays    = (int) $pattern['cycle_days'];
            $effectiveFrom = $this->latestDate(
                $fromDate,
                (string) $pattern['effective_from'],
                $this->nullableString($pattern['join_date'] ?? null),
            );
            $effectiveTo = $this->earliestDate(
                $toDate,
                $this->nullableString($pattern['effective_to'] ?? null),
                $this->nullableString($pattern['resign_date'] ?? null),
            );

            if ($effectiveFrom > $effectiveTo) {
                continue;
            }

            // Indeks rotasi selalu dihitung dari awal pola asli, bukan dari
            // tanggal potong masa kerja/rentang agar fase siklus tidak bergeser.
            $patternStart = new DateTimeImmutable((string) $pattern['effective_from']);
            $start        = new DateTimeImmutable($effectiveFrom);
            $end          = new DateTimeImmutable($effectiveTo);
            $cursor       = $start;

            while ($cursor <= $end) {
                $workDate = $cursor->format(self::DATE_FORMAT);
                $index    = PatternCycle::indexFor($cursor, $patternStart, $cycleDays);
                $shiftId  = $dayMaps[$patternId][$index] ?? null;
                $current = $existing[$employeeId][$workDate] ?? null;
                $cursor  = $cursor->modify('+1 day');

                if ($current !== null && $this->isProtected($current)) {
                    $skipped++;

                    continue;
                }

                if ($this->isUnchanged($current, $shiftId)) {
                    continue;
                }

                if ($current === null) {
                    $inserted++;
                } else {
                    $updated++;
                }

                $rows[] = [
                    'employee_id'      => $employeeId,
                    'work_date'        => $workDate,
                    'shift_id'         => $shiftId,
                    'override_holiday' => 0,
                    'source'           => self::SOURCE_PATTERN,
                    'created_at'       => $timestamp,
                    'updated_at'       => $timestamp,
                ];
                $pairs[] = [
                    'employee_id' => $employeeId,
                    'work_date'   => $workDate,
                ];
            }
        }

        $this->schedules->upsertBatch($rows);
        $this->calculation->enqueueMany($pairs, CalculationService::REASON_SCHEDULE, $now);

        return new PatternGenerationSummary(
            count($patterns),
            $inserted,
            $updated,
            $skipped,
            count($pairs),
        );
    }

    /**
     * Membuat jadwal untuk seluruh hari pada satu bulan.
     *
     * Dipakai halaman Schedule dan command agar penentuan awal/akhir bulan
     * tidak diduplikasi. Bulan kosong berarti bulan berjalan.
     *
     * @param string            $month        bulan `Y-m`, atau string kosong untuk bulan berjalan
     * @param DateTimeImmutable $now          waktu acuan dan penulisan
     * @param int|null          $patternId    ID pola tertentu, atau null untuk semua
     * @param int|null          $departmentId ID departemen, atau null untuk semua
     * @param int|null          $employeeId   ID pegawai tertentu, atau null untuk semua
     *
     * @return PatternGenerationSummary ringkasan jumlah jadwal dan antrian
     *
     * @throws InvalidArgumentException bila format bulan tidak sah
     */
    public function generateMonth(
        string $month,
        DateTimeImmutable $now,
        ?int $patternId = null,
        ?int $departmentId = null,
        ?int $employeeId = null,
    ): PatternGenerationSummary {
        $normalized = trim($month);

        if ($normalized === '') {
            $start = $now->setDate((int) $now->format('Y'), (int) $now->format('n'), 1);
        } else {
            $start = DateTimeImmutable::createFromFormat('!Y-m', $normalized);

            if (! $start instanceof DateTimeImmutable || $start->format('Y-m') !== $normalized) {
                throw new InvalidArgumentException('Bulan harus berformat YYYY-MM.');
            }
        }

        $end = $start->setDate((int) $start->format('Y'), (int) $start->format('n'), (int) $start->format('t'));

        return $this->generateRange($start, $end, $now, $patternId, $departmentId, $employeeId);
    }

    /**
     * Mengambil jadwal yang sudah ada sebagai peta pegawai-tanggal.
     *
     * @param list<int> $employeeIds ID pegawai yang diproses
     * @param string    $fromDate    tanggal awal `Y-m-d`
     * @param string    $toDate      tanggal akhir `Y-m-d`
     *
     * @return array<int, array<string, array<string, mixed>>> peta `[employee][date]`
     */
    private function mapExistingSchedules(array $employeeIds, string $fromDate, string $toDate): array
    {
        $map = [];

        foreach ($this->schedules->findScheduleRange($employeeIds, $fromDate, $toDate) as $row) {
            $map[(int) $row['employee_id']][(string) $row['work_date']] = $row;
        }

        return $map;
    }

    /**
     * Menentukan apakah jadwal lama tidak boleh ditimpa generator.
     *
     * @param array<string, mixed> $row baris jadwal lama
     *
     * @return bool true untuk sumber manual/import
     */
    private function isProtected(array $row): bool
    {
        return in_array((string) ($row['source'] ?? ''), self::PROTECTED_SOURCES, true);
    }

    /**
     * Menentukan apakah jadwal pola sudah sama dengan hasil hitung generator.
     *
     * @param array<string, mixed>|null $current baris jadwal lama, atau null
     * @param int|null                  $shiftId ID shift hasil pola, atau null untuk OFF
     *
     * @return bool true bila tidak perlu ditulis ulang
     */
    private function isUnchanged(?array $current, ?int $shiftId): bool
    {
        if ($current === null) {
            return false;
        }

        $currentShiftId = $current['shift_id'] === null ? null : (int) $current['shift_id'];

        return $currentShiftId === $shiftId && (int) ($current['override_holiday'] ?? 0) === 0;
    }

    /**
     * Memilih tanggal terbesar dari beberapa nilai opsional.
     *
     * @param string      $base  tanggal awal acuan `Y-m-d`
     * @param string|null ...$dates tanggal pembanding `Y-m-d`
     *
     * @return string tanggal terbesar
     */
    private function latestDate(string $base, ?string ...$dates): string
    {
        $result = $base;

        foreach ($dates as $date) {
            if ($date !== null && $date !== '' && $date > $result) {
                $result = $date;
            }
        }

        return $result;
    }

    /**
     * Memilih tanggal terkecil dari beberapa nilai opsional.
     *
     * @param string      $base  tanggal akhir acuan `Y-m-d`
     * @param string|null ...$dates tanggal pembanding `Y-m-d`
     *
     * @return string tanggal terkecil
     */
    private function earliestDate(string $base, ?string ...$dates): string
    {
        $result = $base;

        foreach ($dates as $date) {
            if ($date !== null && $date !== '' && $date < $result) {
                $result = $date;
            }
        }

        return $result;
    }

    /**
     * Mengubah nilai database menjadi string atau null.
     *
     * @param mixed $value nilai dari database
     *
     * @return string|null teks tidak kosong, atau null
     */
    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
