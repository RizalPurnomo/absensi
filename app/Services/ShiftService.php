<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Audit\AuditActor;
use App\Domain\Shift\ShiftDeleteResult;
use App\Domain\Shift\ShiftSaveResult;
use App\Domain\Shift\ShiftStatusResult;
use App\Repositories\ShiftRepository;
use DateTimeImmutable;

/**
 * Use-case pengelolaan shift kerja dan pemicu hitung ulang.
 *
 * Layer: Service. Controller hanya meneruskan input tervalidasi; aturan
 * hubungan jam masuk/pulang dengan penanda lintas hari, posisi istirahat,
 * keunikan kode, dan syarat hapus berada di sini. Query data dilakukan
 * repository.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-4 dan docs/BUSINESS_RULES.md bagian 5.
 */
final class ShiftService
{
    /** Format penyimpanan kolom DATETIME. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** Format masukan jam yang ketat (tanpa detik). */
    private const TIME_INPUT_FORMAT = '!H:i';

    /** Format keluaran jam setelah diurai. */
    private const TIME_OUTPUT_FORMAT = 'H:i';

    /** Batas panjang kolom `shifts.code`. */
    private const MAX_CODE_LENGTH = 20;

    /** Batas panjang kolom `shifts.name`. */
    private const MAX_NAME_LENGTH = 100;

    /** Pola kode shift yang aman dipakai pada antarmuka dan ekspor. */
    private const CODE_PATTERN = '/^[A-Za-z0-9_.-]+$/';

    /** Warna bawaan shift bila pengguna tidak memilih warna. */
    private const DEFAULT_COLOR = '#0d6efd';

    /** Pola warna hex enam digit yang disimpan pada `shifts.color`. */
    private const COLOR_PATTERN = '/^#[0-9a-fA-F]{6}$/';

    /** Batas atas kolom SMALLINT UNSIGNED untuk seluruh nilai menit. */
    private const MAX_MINUTES = 65535;

    /** Jumlah menit dalam satu hari untuk pergeseran shift lintas hari. */
    private const MINUTES_PER_DAY = 1440;

    /** Kolom bisnis shift yang dicatat saat baris dihapus. */
    private const AUDIT_FIELDS = [
        'code',
        'name',
        'color',
        'default_days',
        'start_time',
        'end_time',
        'is_overnight',
        'checkin_open_before_min',
        'checkout_close_after_min',
        'late_tolerance_min',
        'early_leave_tolerance_min',
        'break_start',
        'break_duration_min',
        'min_work_min',
        'overtime_min_min',
        'overtime_step_min',
        'is_active',
    ];

    /**
     * @param ShiftRepository    $repository  akses data shift dan jadwal
     * @param CalculationService $calculation pengantre hitung ulang kehadiran
     * @param AuditService       $audit       pencatat jejak audit perubahan
     */
    public function __construct(
        private readonly ShiftRepository $repository,
        private readonly CalculationService $calculation,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * Mengambil satu halaman shift beserta filter status.
     *
     * Nomor halaman dirapikan agar `?page=999` tidak menampilkan halaman kosong.
     *
     * @param string $search  kata kunci kode/nama, atau string kosong
     * @param string $status  `active`, `inactive`, atau string kosong
     * @param int    $page    nomor halaman mulai 1
     * @param int    $perPage jumlah baris per halaman
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function list(string $search, string $status, int $page, int $perPage): array
    {
        $perPage   = max(1, $perPage);
        $total     = $this->repository->countAll($search, $status);
        $pageCount = max(1, (int) ceil($total / $perPage));
        $page      = min(max(1, $page), $pageCount);

        return [
            'items'   => $this->repository->findPage(
                $search,
                $status,
                $perPage,
                ($page - 1) * $perPage,
            ),
            'total'   => $total,
            'page'    => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Mencari satu shift untuk halaman ubah.
     *
     * @param int $id ID shift
     *
     * @return array<string, mixed>|null baris shift, atau null bila tidak ada
     */
    public function find(int $id): ?array
    {
        return $this->repository->findById($id);
    }

    /**
     * Membuat shift baru.
     *
     * Shift baru belum dipakai jadwal sehingga tidak ada hitung ulang yang
     * perlu diantrikan.
     *
     * Aturan bisnis: FR-MD-4 (jam pulang boleh lebih kecil dari jam masuk
     * hanya bila lintas hari; istirahat harus di dalam rentang shift).
     *
     * @param array<string, mixed> $input data form shift
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return ShiftSaveResult hasil penyimpanan
     *
     * Contoh: `08:00`-`16:00` tanpa lintas hari dengan istirahat 12:00 selama
     * 60 menit => Saved.
     */
    public function create(
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): ShiftSaveResult {
        return $this->persist(null, $input, $now, $actor ?? AuditActor::system());
    }

    /**
     * Mengubah shift lalu mengantrekan jadwal masa kini/depan yang memakainya.
     *
     * @param int                  $id    ID shift
     * @param array<string, mixed> $input data form shift
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return ShiftSaveResult hasil perubahan
     */
    public function update(
        int $id,
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): ShiftSaveResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return ShiftSaveResult::NotFound;
        }

        $result = $this->persist($id, $input, $now, $actor ?? AuditActor::system(), $existing);

        if ($result === ShiftSaveResult::Saved) {
            $this->enqueueAffectedSchedules($id, $now);
        }

        return $result;
    }

    /**
     * Mengubah status aktif shift dan mengantrekan jadwal terdampak.
     *
     * @param int               $id       ID shift
     * @param bool              $isActive true untuk mengaktifkan
     * @param DateTimeImmutable $now      waktu perubahan
     * @param AuditActor|null   $actor    pelaku perubahan, atau null untuk proses sistem
     *
     * @return ShiftStatusResult hasil perubahan status
     */
    public function setStatus(
        int $id,
        bool $isActive,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): ShiftStatusResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return ShiftStatusResult::NotFound;
        }

        if ($isActive && $this->hasDefaultDayConflict((string) ($existing['default_days'] ?? ''), $id)) {
            return ShiftStatusResult::DefaultDayConflict;
        }

        $this->repository->setActive($id, $isActive, $now->format(self::DATETIME_FORMAT));
        $this->audit->updated(
            'shifts',
            $id,
            ['is_active' => $existing['is_active'] ?? null],
            ['is_active' => $isActive ? 1 : 0],
            $actor ?? AuditActor::system(),
            $now,
        );
        $this->enqueueAffectedSchedules($id, $now);

        return ShiftStatusResult::Updated;
    }

    /**
     * Menghapus shift bila belum dipakai jadwal, kehadiran, atau pola jadwal.
     *
     * Aturan bisnis: T-012 (shift yang dipakai tidak dapat dihapus, hanya
     * dinonaktifkan).
     *
     * @param int               $id    ID shift
     * @param DateTimeImmutable $now   waktu penghapusan
     * @param AuditActor|null   $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return ShiftDeleteResult hasil penghapusan
     */
    public function delete(
        int $id,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): ShiftDeleteResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return ShiftDeleteResult::NotFound;
        }

        if ($this->repository->isInUse($id)) {
            return ShiftDeleteResult::InUse;
        }

        $this->repository->delete($id);
        $this->audit->deleted(
            'shifts',
            $id,
            array_intersect_key($existing, array_flip(self::AUDIT_FIELDS)),
            $actor ?? AuditActor::system(),
            $now,
        );

        return ShiftDeleteResult::Deleted;
    }

    /**
     * Memvalidasi input lalu menyimpan shift baru atau perubahan.
     *
     * @param int|null             $id       ID shift yang diubah, atau null untuk membuat baru
     * @param array<string, mixed> $input    data form shift
     * @param DateTimeImmutable    $now      waktu penyimpanan
     * @param AuditActor           $actor    pelaku perubahan
     * @param array<string, mixed>|null $existing baris lama saat mengubah
     *
     * @return ShiftSaveResult hasil validasi dan penyimpanan
     */
    private function persist(
        ?int $id,
        array $input,
        DateTimeImmutable $now,
        AuditActor $actor,
        ?array $existing = null,
    ): ShiftSaveResult {
        $code        = trim((string) ($input['code'] ?? ''));
        $name        = trim((string) ($input['name'] ?? ''));
        $isOvernight = $this->toBool($input['is_overnight'] ?? false);
        $isActive    = $this->toBool($input['is_active'] ?? false);

        if (! $this->isValidCode($code)) {
            return ShiftSaveResult::InvalidCode;
        }

        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return ShiftSaveResult::InvalidName;
        }

        if ($this->repository->codeExists($code, $id)) {
            return ShiftSaveResult::DuplicateCode;
        }

        $color = $this->normalizeColor($input['color'] ?? null);

        if ($color === false) {
            return ShiftSaveResult::InvalidColor;
        }

        $defaultDays = $this->normalizeDefaultDays($input['default_days'] ?? null);

        if ($defaultDays === false) {
            return ShiftSaveResult::InvalidDefaultDay;
        }

        if ($isActive && $this->hasDefaultDayConflict($defaultDays, $id)) {
            return ShiftSaveResult::DuplicateDefaultDay;
        }

        $startTime = $this->parseTime($input['start_time'] ?? null);
        $endTime   = $this->parseTime($input['end_time'] ?? null);

        if ($startTime === false || $endTime === false || $startTime === $endTime) {
            return ShiftSaveResult::InvalidTime;
        }

        if (($endTime < $startTime) !== $isOvernight) {
            return ShiftSaveResult::InvalidOvernight;
        }

        $minutes = $this->parseMinutes($input);

        if ($minutes === null) {
            return ShiftSaveResult::InvalidNumber;
        }

        $breakStart = $this->parseOptionalTime($input['break_start'] ?? null);

        if ($breakStart === false) {
            return ShiftSaveResult::InvalidTime;
        }

        if (! $this->isValidBreak($startTime, $endTime, $isOvernight, $breakStart, $minutes['break_duration_min'])) {
            return ShiftSaveResult::InvalidBreak;
        }

        $data = [
            'code'                      => $code,
            'name'                      => $name,
            'color'                     => $color,
            'default_days'              => $defaultDays,
            'start_time'                => $startTime,
            'end_time'                  => $endTime,
            'is_overnight'              => $isOvernight ? 1 : 0,
            'checkin_open_before_min'   => $minutes['checkin_open_before_min'],
            'checkout_close_after_min'  => $minutes['checkout_close_after_min'],
            'late_tolerance_min'        => $minutes['late_tolerance_min'],
            'early_leave_tolerance_min' => $minutes['early_leave_tolerance_min'],
            'break_start'               => $breakStart === null ? null : $breakStart,
            'break_duration_min'        => $minutes['break_duration_min'],
            'min_work_min'              => $minutes['min_work_min'],
            'overtime_min_min'          => $minutes['overtime_min_min'],
            'overtime_step_min'         => $minutes['overtime_step_min'],
            'is_active'                 => $isActive ? 1 : 0,
        ];

        if ($id === null) {
            $newId = $this->repository->insert(
                $data + ['created_at' => $now->format(self::DATETIME_FORMAT)],
            );
            $this->audit->created('shifts', $newId, $data, $actor, $now);

            return ShiftSaveResult::Saved;
        }

        $this->repository->update($id, $data + ['updated_at' => $now->format(self::DATETIME_FORMAT)]);
        $this->audit->updated('shifts', $id, $existing ?? [], $data, $actor, $now);

        return ShiftSaveResult::Saved;
    }

    /**
     * Memeriksa kode shift wajib, panjang, dan polanya.
     *
     * @param string $code kode yang sudah dipangkas
     *
     * @return bool true bila kode sah
     */
    private function isValidCode(string $code): bool
    {
        return $code !== ''
            && mb_strlen($code) <= self::MAX_CODE_LENGTH
            && preg_match(self::CODE_PATTERN, $code) === 1;
    }

    /**
     * Mengurai seluruh nilai menit form sekaligus.
     *
     * @param array<string, mixed> $input data form shift
     *
     * @return array<string, int>|null nilai menit, atau null bila ada yang tidak sah
     */
    private function parseMinutes(array $input): ?array
    {
        $fields = [
            'checkin_open_before_min',
            'checkout_close_after_min',
            'late_tolerance_min',
            'early_leave_tolerance_min',
            'break_duration_min',
            'min_work_min',
            'overtime_min_min',
            'overtime_step_min',
        ];

        $minutes = [];

        foreach ($fields as $field) {
            $value = $this->parseMinuteValue($input[$field] ?? null);

            if ($value === null) {
                return null;
            }

            $minutes[$field] = $value;
        }

        return $minutes;
    }

    /**
     * Mengubah satu nilai menit form menjadi bilangan bulat tidak negatif.
     *
     * @param mixed $value nilai mentah dari form
     *
     * @return int|null nilai menit, atau null bila kosong/negatif/melebihi batas
     */
    private function parseMinuteValue(mixed $value): ?int
    {
        $text = trim((string) $value);

        if ($text === '' || ! ctype_digit($text)) {
            return null;
        }

        $minutes = (int) $text;

        return $minutes <= self::MAX_MINUTES ? $minutes : null;
    }

    /**
     * Memeriksa posisi istirahat di dalam rentang shift.
     *
     * Istirahat wajib memiliki jam mulai bila durasinya lebih dari nol, dan
     * tidak boleh memiliki jam mulai bila durasinya nol. Untuk shift lintas
     * hari, jam istirahat yang lebih kecil dari jam masuk dianggap terjadi
     * pada hari berikutnya.
     *
     * @param string      $startTime     jam masuk `H:i`
     * @param string      $endTime       jam pulang `H:i`
     * @param bool        $isOvernight   true bila shift lintas hari
     * @param string|null $breakStart    jam mulai istirahat, atau null
     * @param int         $breakDuration durasi istirahat dalam menit
     *
     * @return bool true bila istirahat sah
     */
    private function isValidBreak(
        string $startTime,
        string $endTime,
        bool $isOvernight,
        ?string $breakStart,
        int $breakDuration,
    ): bool {
        if ($breakDuration === 0 && $breakStart !== null) {
            return false;
        }

        if ($breakDuration > 0 && $breakStart === null) {
            return false;
        }

        if ($breakDuration === 0) {
            return true;
        }

        $startMinutes  = $this->timeToMinutes($startTime);
        $endMinutes    = $this->timeToMinutes($endTime) + ($isOvernight ? self::MINUTES_PER_DAY : 0);
        $breakMinutes  = $this->timeToMinutes((string) $breakStart);

        if ($isOvernight && $breakMinutes < $startMinutes) {
            $breakMinutes += self::MINUTES_PER_DAY;
        }

        return $breakMinutes >= $startMinutes
            && $breakMinutes + $breakDuration <= $endMinutes;
    }

    /**
     * Mengurai jam secara ketat agar nilai seperti `25:00` ditolak.
     *
     * @param mixed $value nilai jam dari form
     *
     * @return string|false jam `H:i`, atau false bila tidak valid
     */
    private function parseTime(mixed $value): string|false
    {
        $text = trim((string) $value);
        $time = DateTimeImmutable::createFromFormat(self::TIME_INPUT_FORMAT, $text);

        if (! $time instanceof DateTimeImmutable || $time->format(self::TIME_OUTPUT_FORMAT) !== $text) {
            return false;
        }

        return $time->format(self::TIME_OUTPUT_FORMAT);
    }

    /**
     * Mengurai jam istirahat opsional.
     *
     * @param mixed $value nilai jam dari form
     *
     * @return string|null|false jam `H:i`, null bila kosong, atau false bila tidak valid
     */
    private function parseOptionalTime(mixed $value): string|null|false
    {
        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        return $this->parseTime($text);
    }

    /**
     * Mengubah jam `H:i` menjadi jumlah menit sejak tengah malam.
     *
     * @param string $time jam `H:i`
     *
     * @return int jumlah menit
     */
    private function timeToMinutes(string $time): int
    {
        $parts = explode(':', $time);

        return (int) $parts[0] * 60 + (int) ($parts[1] ?? 0);
    }

    /**
     * Menormalkan warna shift menjadi hex enam digit huruf kecil.
     *
     * Aturan bisnis: T-038 (warna opsional, bawaan `#0d6efd`).
     *
     * @param mixed $value nilai input warna, atau null/kosong untuk bawaan
     *
     * @return string|false warna `#RRGGBB`, atau false bila format tidak sah
     *
     * Contoh: `#FF5733` => `#ff5733`; `''` => `#0d6efd`; `merah` => false.
     */
    private function normalizeColor(mixed $value): string|false
    {
        $text = trim((string) $value);

        if ($text === '') {
            return self::DEFAULT_COLOR;
        }

        return preg_match(self::COLOR_PATTERN, $text) === 1 ? strtolower($text) : false;
    }

    /**
     * Menormalkan hari default menjadi digit ISO-8601 terurut tanpa duplikat.
     *
     * Aturan bisnis: T-038 (1 = Senin sampai 7 = Minggu).
     *
     * @param mixed $value daftar hari dari checkbox atau string digit
     *
     * @return string|false digit hari terurut, atau false bila ada nilai di luar 1–7
     *
     * Contoh: `['5', '1', '3', '1']` => `'135'`; `['8']` => false.
     */
    private function normalizeDefaultDays(mixed $value): string|false
    {
        $text  = is_array($value) ? '' : trim((string) $value);
        $items = is_array($value) ? $value : ($text === '' ? [] : str_split($text));
        $days  = [];

        foreach ($items as $item) {
            $day = trim((string) $item);

            if (! ctype_digit($day) || (int) $day < 1 || (int) $day > 7) {
                return false;
            }

            $days[(int) $day] = true;
        }

        ksort($days);

        return implode('', array_map(static fn (int $day): string => (string) $day, array_keys($days)));
    }

    /**
     * Memeriksa apakah hari default bentrok dengan shift aktif lain.
     *
     * Aturan bisnis: T-038 (satu hari hanya boleh menjadi default satu shift aktif).
     *
     * @param string   $defaultDays digit hari yang akan disimpan
     * @param int|null $excludeId   ID shift yang sedang diubah, atau null untuk baru
     *
     * @return bool true bila ada hari yang sudah dipakai shift aktif lain
     */
    private function hasDefaultDayConflict(string $defaultDays, ?int $excludeId): bool
    {
        if ($defaultDays === '') {
            return false;
        }

        $days = str_split($defaultDays);

        foreach ($this->repository->findActiveDefaultDays($excludeId) as $shift) {
            if (array_intersect($days, str_split($shift['default_days'])) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mengubah nilai checkbox menjadi boolean.
     *
     * @param mixed $value nilai `1`, `0`, `true`, atau string kosong
     *
     * @return bool true bila dicentang
     */
    private function toBool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'on'], true);
    }

    /**
     * Mengantrekan jadwal masa kini/depan yang memakai shift.
     *
     * @param int               $shiftId ID shift yang berubah
     * @param DateTimeImmutable $now     waktu perubahan
     */
    private function enqueueAffectedSchedules(int $shiftId, DateTimeImmutable $now): void
    {
        $pairs = $this->repository->findAffectedSchedulePairs(
            $shiftId,
            $now->format('Y-m-d'),
        );

        $this->calculation->enqueueMany($pairs, CalculationService::REASON_SHIFT, $now);
    }
}
