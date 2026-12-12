<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Audit\AuditActor;
use App\Domain\Schedule\PatternCycle;
use App\Domain\Schedule\PatternDeleteResult;
use App\Domain\Schedule\PatternSaveResult;
use App\Repositories\SchedulePatternRepository;
use DateTimeImmutable;

/**
 * Use-case pengelolaan pola jadwal mingguan dan rotasi.
 *
 * Layer: Service. Controller hanya meneruskan input tervalidasi; aturan
 * pegawai aktif, tanggal efektif, panjang siklus, pola mingguan berbasis
 * Senin, kelengkapan komposisi hari, dan larangan rentang bertumpang tindih
 * berada di sini. Query data dilakukan repository.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-2 dan docs/TASKS.md T-015.
 */
final class SchedulePatternService
{
    /** Format penyimpanan kolom DATETIME. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** Format masukan tanggal yang ketat. */
    private const DATE_INPUT_FORMAT = '!Y-m-d';

    /** Format keluaran tanggal setelah diurai. */
    private const DATE_OUTPUT_FORMAT = 'Y-m-d';

    /** Nilai shift yang berarti hari off. */
    private const SHIFT_OFF = 'off';

    /**
     * @param SchedulePatternRepository $repository akses data pola dan komposisi hari
     * @param AuditService              $audit      pencatat jejak audit perubahan
     */
    public function __construct(
        private readonly SchedulePatternRepository $repository,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * Mengambil satu halaman pola beserta ringkasan komposisi harinya.
     *
     * @param string   $search       kata kunci nomor pegawai/nama, atau string kosong
     * @param int|null $departmentId ID departemen, atau null untuk semua
     * @param int      $page         nomor halaman mulai 1
     * @param int      $perPage      jumlah baris per halaman
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function list(string $search, ?int $departmentId, int $page, int $perPage): array
    {
        $perPage   = max(1, $perPage);
        $total     = $this->repository->countAll($search, $departmentId);
        $pageCount = max(1, (int) ceil($total / $perPage));
        $page      = min(max(1, $page), $pageCount);
        $items     = $this->repository->findPage(
            $search,
            $departmentId,
            $perPage,
            ($page - 1) * $perPage,
        );
        $dayMaps = $this->repository->findDayMaps(array_map(
            static fn (array $item): int => (int) $item['id'],
            $items,
        ));
        $items = array_map(
            static function (array $item) use ($dayMaps): array {
                $patternId = (int) $item['id'];
                $days      = $dayMaps[$patternId] ?? [];
                $working   = count(array_filter(
                    $days,
                    static fn (?int $shiftId): bool => $shiftId !== null,
                ));

                $item['working_days']  = $working;
                $item['off_days']      = (int) $item['cycle_days'] - $working;
                $item['cycle_label']   = PatternCycle::describe((int) $item['cycle_days']);

                return $item;
            },
            $items,
        );

        return [
            'items'   => $items,
            'total'   => $total,
            'page'    => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Mencari satu pola beserta peta komposisi harinya.
     *
     * @param int $id ID pola
     *
     * @return array<string, mixed>|null baris pola dengan kunci `days`, atau null
     */
    public function find(int $id): ?array
    {
        $pattern = $this->repository->findById($id);

        if ($pattern === null) {
            return null;
        }

        $pattern['days'] = $this->repository->findDayMap($id);

        return $pattern;
    }

    /**
     * Mengambil pegawai aktif untuk pilihan formulir.
     *
     * @return list<array<string, mixed>> baris pegawai beserta departemen
     */
    public function employeeOptions(): array
    {
        return $this->repository->findEmployeeOptions();
    }

    /**
     * Mengambil seluruh shift untuk pilihan komposisi hari.
     *
     * @return list<array<string, mixed>> baris shift aktif maupun nonaktif
     */
    public function shiftOptions(): array
    {
        return $this->repository->findShiftOptions();
    }

    /**
     * Mengambil departemen untuk filter daftar pola.
     *
     * @return list<array<string, mixed>> baris `id`, `code`, `name`
     */
    public function departmentOptions(): array
    {
        return $this->repository->findDepartmentOptions();
    }

    /**
     * Membuat pola baru setelah seluruh aturan validasi terpenuhi.
     *
     * Aturan bisnis: pola mingguan (7 hari) wajib dimulai hari Senin dan
     * memakai indeks 0 = Senin; pola rotasi memakai siklus 1-31 hari. Rentang
     * pola milik pegawai yang sama tidak boleh bertumpang tindih agar hasil
     * generate tidak ambigu.
     *
     * @param array<string, mixed> $input data form: employee_id, effective_from, effective_to, cycle_days, days
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return PatternSaveResult hasil validasi dan penyimpanan
     *
     * Contoh: pegawai 5, mulai Senin 2026-12-07, siklus 7 => pola mingguan.
     */
    public function create(
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): PatternSaveResult {
        $validation = $this->validate($input, null);

        if ($validation instanceof PatternSaveResult) {
            return $validation;
        }

        $newId = $this->repository->insertWithDays(
            $validation['pattern'] + ['created_at' => $now->format(self::DATETIME_FORMAT)],
            $validation['days'],
        );
        $this->audit->created(
            'schedule_patterns',
            $newId,
            $validation['pattern'] + ['days' => $validation['days']],
            $actor ?? AuditActor::system(),
            $now,
        );

        return PatternSaveResult::Saved;
    }

    /**
     * Memperbarui pola dan mengganti seluruh komposisi harinya.
     *
     * @param int                  $id    ID pola
     * @param array<string, mixed> $input data form yang sama dengan create
     * @param DateTimeImmutable    $now   waktu perubahan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return PatternSaveResult hasil validasi dan penyimpanan
     */
    public function update(
        int $id,
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): PatternSaveResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return PatternSaveResult::NotFound;
        }

        $validation = $this->validate($input, $id);

        if ($validation instanceof PatternSaveResult) {
            return $validation;
        }

        $oldDays = $this->repository->findDayMap($id);
        $this->repository->updateWithDays(
            $id,
            $validation['pattern'] + ['updated_at' => $now->format(self::DATETIME_FORMAT)],
            $validation['days'],
        );
        $this->audit->updated(
            'schedule_patterns',
            $id,
            $this->patternValues($existing, $oldDays),
            $validation['pattern'] + ['days' => $validation['days']],
            $actor ?? AuditActor::system(),
            $now,
        );

        return PatternSaveResult::Saved;
    }

    /**
     * Menghapus pola beserta komposisi harinya.
     *
     * Jadwal yang sudah pernah digenerate tidak dihapus; generator berikutnya
     * berhenti memperbarui tanggal setelah pola hilang.
     *
     * @param int               $id    ID pola
     * @param DateTimeImmutable $now   waktu penghapusan
     * @param AuditActor|null   $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return PatternDeleteResult hasil penghapusan
     */
    public function delete(
        int $id,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): PatternDeleteResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return PatternDeleteResult::NotFound;
        }

        $days = $this->repository->findDayMap($id);
        $this->repository->delete($id);
        $this->audit->deleted(
            'schedule_patterns',
            $id,
            $this->patternValues($existing, $days),
            $actor ?? AuditActor::system(),
            $now,
        );

        return PatternDeleteResult::Deleted;
    }

    /**
     * Menyusun nilai pola yang dicatat pada jejak audit.
     *
     * @param array<string, mixed>     $pattern baris pola dari repository
     * @param array<int, int|null>     $days    komposisi shift per indeks hari
     *
     * @return array<string, mixed> kolom bisnis pola beserta komposisi hari
     */
    private function patternValues(array $pattern, array $days): array
    {
        return [
            'employee_id'    => (int) $pattern['employee_id'],
            'effective_from' => (string) $pattern['effective_from'],
            'effective_to'   => $pattern['effective_to'] === null
                ? null
                : (string) $pattern['effective_to'],
            'cycle_days'     => (int) $pattern['cycle_days'],
            'days'           => $days,
        ];
    }

    /**
     * Memvalidasi input pola dan menyusun data siap simpan.
     *
     * @param array<string, mixed> $input     data form
     * @param int|null             $patternId ID pola saat mengubah, atau null saat membuat
     *
     * @return array{pattern: array<string, mixed>, days: array<int, int|null>}|PatternSaveResult
     *         data siap simpan atau hasil kegagalan
     */
    private function validate(array $input, ?int $patternId): array|PatternSaveResult
    {
        $employeeId = $this->positiveInt($input['employee_id'] ?? null);
        $employee   = $employeeId === null ? null : $this->repository->findEmployeeState($employeeId);

        if ($employee === null || $employee['status'] !== 'active') {
            return PatternSaveResult::InvalidEmployee;
        }

        $startDate = $this->parseDate($input['effective_from'] ?? null);
        $endDate   = $this->parseDate($input['effective_to'] ?? null, true);

        if ($startDate === false || $endDate === false) {
            return PatternSaveResult::InvalidDate;
        }

        if ($endDate !== null && $startDate > $endDate) {
            return PatternSaveResult::InvalidRange;
        }

        $cycleDays = $this->positiveInt($input['cycle_days'] ?? null);

        if ($cycleDays === null || ! PatternCycle::isValidCycle($cycleDays)) {
            return PatternSaveResult::InvalidCycle;
        }

        if ($cycleDays === PatternCycle::WEEKLY_DAYS
            && ! PatternCycle::isWeeklyStart(new DateTimeImmutable($startDate))) {
            return PatternSaveResult::InvalidWeeklyStart;
        }

        $days = $this->parseDays($input['days'] ?? null, $cycleDays);

        if ($days === false) {
            return PatternSaveResult::InvalidDay;
        }

        if ($this->repository->hasOverlap($employeeId, $startDate, $endDate, $patternId)) {
            return PatternSaveResult::Overlap;
        }

        return [
            'pattern' => [
                'employee_id'    => $employeeId,
                'effective_from' => $startDate,
                'effective_to'   => $endDate,
                'cycle_days'     => $cycleDays,
            ],
            'days' => $days,
        ];
    }

    /**
     * Mengurai komposisi hari sesuai panjang siklus.
     *
     * Setiap indeks 0 sampai cycle-1 wajib ada; nilai `off`/kosong berarti
     * tanpa shift dan ID shift harus benar-benar ada. Indeks di luar siklus
     * diabaikan sehingga formulir dapat mengirim baris cadangan.
     *
     * @param mixed $value     nilai `days` dari form
     * @param int   $cycleDays panjang siklus
     *
     * @return array<int, int|null>|false peta indeks ke ID shift, atau false bila tidak valid
     */
    private function parseDays(mixed $value, int $cycleDays): array|false
    {
        if (! is_array($value)) {
            return false;
        }

        $days = [];

        for ($index = 0; $index < $cycleDays; $index++) {
            if (! array_key_exists($index, $value)) {
                return false;
            }

            $raw = trim((string) $value[$index]);

            if ($raw === '' || $raw === self::SHIFT_OFF) {
                $days[$index] = null;

                continue;
            }

            $shiftId = $this->positiveInt($raw);

            if ($shiftId === null || ! $this->repository->shiftExists($shiftId)) {
                return false;
            }

            $days[$index] = $shiftId;
        }

        return $days;
    }

    /**
     * Mengurai tanggal secara ketat agar tanggal palsu seperti 2026-02-31 ditolak.
     *
     * @param mixed $value    nilai tanggal dari form
     * @param bool  $nullable true bila nilai kosong boleh menjadi null
     *
     * @return string|null|false tanggal `Y-m-d`, null bila opsional dan kosong, atau false
     */
    private function parseDate(mixed $value, bool $nullable = false): string|null|false
    {
        $text = trim((string) $value);

        if ($text === '' && $nullable) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat(self::DATE_INPUT_FORMAT, $text);

        if (! $date instanceof DateTimeImmutable || $date->format(self::DATE_OUTPUT_FORMAT) !== $text) {
            return false;
        }

        return $date->format(self::DATE_OUTPUT_FORMAT);
    }

    /**
     * Mengubah nilai opsional menjadi ID positif atau null.
     *
     * @param mixed $value nilai mentah dari form
     *
     * @return int|null ID positif, atau null bila kosong/tidak valid
     */
    private function positiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $text = trim((string) $value);

        if (! ctype_digit($text)) {
            return null;
        }

        $id = (int) $text;

        return $id > 0 ? $id : null;
    }
}
