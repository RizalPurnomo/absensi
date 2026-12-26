<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Schedule\ScheduleAssignResult;
use App\Repositories\AttendanceDailyRepository;
use App\Repositories\HolidayRepository;
use App\Repositories\ScheduleRepository;
use DateTimeImmutable;

/**
 * Use-case penjadwalan manual per pegawai per hari.
 *
 * Layer: Service. Menyusun grid bulanan, memvalidasi penugasan tunggal maupun
 * massal, menulis `schedules` secara idempoten, dan mengantrekan hari yang
 * benar-benar berubah. Query data dilakukan repository; controller hanya
 * meneruskan input tervalidasi.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-1, docs/BUSINESS_RULES.md bagian 5, dan
 * docs/UI_REPORTS.md bagian 7.3 (grid bulanan).
 */
final class ScheduleService
{
    /** Format masukan tanggal yang ketat. */
    private const DATE_INPUT_FORMAT = '!Y-m-d';

    /** Format penyimpanan/keluaran tanggal. */
    private const DATE_FORMAT = 'Y-m-d';

    /** Format masukan bulan pada filter grid. */
    private const MONTH_INPUT_FORMAT = '!Y-m-d';

    /** Format keluaran bulan pada filter grid. */
    private const MONTH_FORMAT = 'Y-m';

    /** Format penyimpanan kolom DATETIME. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** Sumber jadwal yang ditulis oleh penugasan manual. */
    private const SOURCE_MANUAL = 'manual';

    /** Batas rentang penugasan massal agar satu aksi tidak terlalu besar. */
    public const MAX_RANGE_DAYS = 366;

    /** Label hari singkat berindeks ISO-8601 (1 = Senin, 7 = Minggu). */
    private const WEEKDAY_LABELS = [
        1 => 'Sen',
        2 => 'Sel',
        3 => 'Rab',
        4 => 'Kam',
        5 => 'Jum',
        6 => 'Sab',
        7 => 'Min',
    ];

    /**
     * @param ScheduleRepository        $repository  akses data jadwal, pegawai, dan shift
     * @param CalculationService        $calculation pengantre hitung ulang kehadiran
     * @param HolidayRepository         $holidays    sumber tanggal libur berlaku untuk header grid
     * @param AttendanceDailyRepository $attendance  sumber indikator kehadiran untuk grid
     */
    public function __construct(
        private readonly ScheduleRepository $repository,
        private readonly CalculationService $calculation,
        private readonly HolidayRepository $holidays,
        private readonly AttendanceDailyRepository $attendance,
    ) {
    }

    /**
     * Menyusun grid jadwal satu bulan untuk pegawai pada satu departemen.
     *
     * Seluruh jadwal bulan itu diambil dalam satu query lalu dipetakan di
     * memori, sehingga jumlah query tidak bertambah sesuai jumlah pegawai
     * (menghindari N+1 pada grid 200 pegawai x 31 hari).
     *
     * Aturan bisnis: UI_REPORTS bagian 7.3 (baris pegawai, kolom tanggal, sel
     * berisi kode shift atau OFF).
     *
     * @param int|null          $departmentId ID departemen, atau null untuk semua
     * @param string            $month        bulan `Y-m`, atau string kosong untuk bulan berjalan
     * @param DateTimeImmutable $now          waktu acuan saat bulan tidak valid/kosong
     *
     * @return array{
     *     month: string,
     *     month_start: string,
     *     month_end: string,
     *     previous_month: string,
     *     next_month: string,
     *     days: list<array{day: int, date: string, weekday: int, weekday_label: string, is_weekend: bool}>,
     *     holiday_dates: list<string>,
     *     holiday_scope: array{global: list<string>, by_department: array<int, list<string>>},
     *     indicators: array<int, array<string, array{status: string, late_minutes: int, early_leave_minutes: int, exception_type_id: ?int}>>,
     *     employees: list<array<string, mixed>>,
     *     departments: list<array<string, mixed>>,
     *     shifts: list<array<string, mixed>>
     * }
     *
     * Contoh: department 1, month "2026-12" => 2 pegawai dengan 31 sel per baris.
     */
    public function grid(?int $departmentId, string $month, DateTimeImmutable $now): array
    {
        $range     = $this->resolveMonth($month, $now);
        $employees = $this->repository->findEmployeesForGrid(
            $departmentId,
            $range['month_start'],
            $range['month_end'],
        );
        $employeeIds = array_map(
            static fn (array $employee): int => (int) $employee['id'],
            $employees,
        );
        $schedules = $this->repository->findScheduleRange(
            $employeeIds,
            $range['month_start'],
            $range['month_end'],
        );
        $holidayDates = $this->holidays->findDatesInRange(
            $range['month_start'],
            $range['month_end'],
            $departmentId,
        );
        $holidayScope = $this->holidays->findHolidayScopeMap(
            $range['month_start'],
            $range['month_end'],
        );
        $indicators = $this->attendance->findIndicatorsByRange(
            $employeeIds,
            $range['month_start'],
            $range['month_end'],
        );

        return [
            'month'          => $range['month'],
            'month_start'    => $range['month_start'],
            'month_end'      => $range['month_end'],
            'previous_month' => $range['previous_month'],
            'next_month'     => $range['next_month'],
            'days'           => $range['days'],
            'holiday_dates'  => $holidayDates,
            'holiday_scope'  => $holidayScope,
            'indicators'     => $indicators,
            'employees'      => $this->attachCells($employees, $range['days'], $schedules),
            'departments'    => $this->repository->findDepartmentOptions(),
            'shifts'         => $this->repository->findActiveShiftOptions(),
        ];
    }

    /**
     * Mengambil departemen untuk filter grid dan pilihan penugasan massal.
     *
     * @return list<array<string, mixed>> baris `id`, `code`, `name`
     */
    public function departmentOptions(): array
    {
        return $this->repository->findDepartmentOptions();
    }

    /**
     * Mengambil pegawai aktif untuk pilihan pada form penugasan.
     *
     * @param int|null $departmentId ID departemen, atau null untuk semua
     *
     * @return list<array<string, mixed>> baris pegawai beserta kode departemen
     */
    public function employeeOptions(?int $departmentId): array
    {
        return $this->repository->findEmployeeOptions($departmentId);
    }

    /**
     * Mengambil shift aktif untuk pilihan pada form penugasan.
     *
     * @return list<array<string, mixed>> baris shift terurut jam masuk
     */
    public function shiftOptions(): array
    {
        return $this->repository->findActiveShiftOptions();
    }

    /**
     * Menyimpan satu sel jadwal (paint) untuk satu pegawai dan satu tanggal.
     *
     * Dipakai endpoint AJAX grid. Hanya sel yang berubah yang ditulis dan
     * diantrikan. Saat tanggal adalah libur berlaku dan shift non-OFF dipilih,
     * pemanggil wajib mengirim konfirmasi `override_holiday`; tanpa konfirmasi
     * method mengembalikan status `confirm_override`.
     *
     * Aturan bisnis: docs/PRD.md FR-PRC-1, docs/BUSINESS_RULES.md bagian 3/5.
     *
     * @param array<string, mixed> $input data: employee_id, work_date, shift_id, override_holiday, confirmed_override
     * @param DateTimeImmutable    $now   waktu penyimpanan
     *
     * @return array{status: string, message: string, cell?: array<string, mixed>}
     *     status `saved`, `noop`, `confirm_override`, atau `error`
     */
    public function paint(array $input, DateTimeImmutable $now): array
    {
        $employeeId = $this->positiveInt($input['employee_id'] ?? null);
        $workDate   = $this->parseDate($input['work_date'] ?? null);

        if ($employeeId === null || $workDate === false) {
            return ['status' => 'error', 'message' => 'Pegawai atau tanggal tidak valid.'];
        }

        $states = $this->repository->findEmployeeStates([$employeeId]);
        $state  = $states[$employeeId] ?? null;

        if ($state === null || $state['status'] !== 'active') {
            return ['status' => 'error', 'message' => 'Pegawai tidak ditemukan atau sudah nonaktif.'];
        }

        $departmentId = (int) $state['department_id'];
        $shiftId      = $this->parseShiftId($input['shift_id'] ?? null);

        if ($shiftId === false) {
            return ['status' => 'error', 'message' => 'Shift tidak ditemukan atau sudah nonaktif.'];
        }

        $isHoliday = $this->holidays->existsForEmployeeOn($workDate, $departmentId);
        $confirmed = $this->isChecked($input['confirmed_override'] ?? null);
        $override  = $this->isChecked($input['override_holiday'] ?? null);

        if ($isHoliday && $shiftId !== null && ! $confirmed && ! $override) {
            return [
                'status'      => 'confirm_override',
                'message'     => 'Tanggal ini adalah hari libur. Tetap terapkan shift dan tandai override libur?',
                'is_holiday'  => true,
            ];
        }

        $isOverride = $isHoliday && $shiftId !== null && ($confirmed || $override);
        $existing   = $this->repository->findScheduleRange([$employeeId], $workDate, $workDate);
        $current    = $existing[0] ?? null;

        // Sel kosong + kuas OFF = tidak ada perubahan nyata.
        if ($current === null && $shiftId === null && ! $isOverride) {
            return [
                'status'  => 'noop',
                'message' => 'Jadwal tidak berubah.',
                'cell'    => $this->cellPayload($employeeId, $workDate, null),
            ];
        }

        if (! $this->isChanged($current, $shiftId, $isOverride)) {
            return [
                'status'  => 'noop',
                'message' => 'Jadwal tidak berubah.',
                'cell'    => $this->cellPayload($employeeId, $workDate, $current),
            ];
        }

        $timestamp = $now->format(self::DATETIME_FORMAT);
        $row       = [
            'employee_id'      => $employeeId,
            'work_date'        => $workDate,
            'shift_id'         => $shiftId,
            'override_holiday' => $isOverride ? 1 : 0,
            'source'           => self::SOURCE_MANUAL,
            'created_at'       => $timestamp,
            'updated_at'       => $timestamp,
        ];

        $this->repository->upsertBatch([$row]);
        $this->calculation->enqueueMany([
            ['employee_id' => $employeeId, 'work_date' => $workDate],
        ], CalculationService::REASON_SCHEDULE, $now);

        $shiftCode  = null;
        $shiftColor = null;

        if ($shiftId !== null) {
            $shift = $this->findActiveShiftById($shiftId);
            $shiftCode  = $shift['code'] ?? null;
            $shiftColor = $shift['color'] ?? null;
        }

        return [
            'status'  => 'saved',
            'message' => 'Jadwal disimpan.',
            'cell'    => [
                'employee_id'      => $employeeId,
                'work_date'        => $workDate,
                'shift_id'         => $shiftId,
                'shift_code'       => $shiftCode,
                'shift_color'      => $shiftColor,
                'override_holiday' => $isOverride,
                'source'           => self::SOURCE_MANUAL,
                'is_holiday'       => $isHoliday,
            ],
        ];
    }

    /**
     * Mengambil satu shift aktif berdasarkan ID.
     *
     * @param int $shiftId ID shift
     *
     * @return array<string, mixed>|null baris shift atau null
     */
    private function findActiveShiftById(int $shiftId): ?array
    {
        foreach ($this->repository->findActiveShiftOptions() as $shift) {
            if ((int) $shift['id'] === $shiftId) {
                return $shift;
            }
        }

        return null;
    }

    /**
     * Menyusun payload sel dari baris jadwal yang sudah ada.
     *
     * @param int                       $employeeId ID pegawai
     * @param string                    $workDate   tanggal `Y-m-d`
     * @param array<string, mixed>|null $current    baris jadwal atau null
     *
     * @return array<string, mixed> payload sel
     */
    private function cellPayload(int $employeeId, string $workDate, ?array $current): array
    {
        if ($current === null) {
            return [
                'employee_id'      => $employeeId,
                'work_date'        => $workDate,
                'shift_id'         => null,
                'shift_code'       => null,
                'shift_color'      => null,
                'override_holiday' => false,
                'source'           => null,
            ];
        }

        $shiftId = $current['shift_id'] === null ? null : (int) $current['shift_id'];
        $shift   = $shiftId !== null ? $this->findActiveShiftById($shiftId) : null;

        return [
            'employee_id'      => $employeeId,
            'work_date'        => $workDate,
            'shift_id'         => $shiftId,
            'shift_code'       => $current['shift_code'] ?? ($shift['code'] ?? null),
            'shift_color'      => $shift['color'] ?? null,
            'override_holiday' => (int) ($current['override_holiday'] ?? 0) === 1,
            'source'           => (string) ($current['source'] ?? ''),
        ];
    }

    /**
     * Menugaskan shift ke satu atau banyak pegawai pada rentang tanggal.
     *
     * Aturan bisnis: penugasan manual selalu menulis `source = manual`, sehingga
     * boleh menimpa jadwal hasil pola. Bila daftar pegawai kosong tetapi
     * departemen dipilih, penugasan berlaku untuk seluruh pegawai aktif pada
     * departemen tersebut. Hanya sel yang nilainya berubah yang ditulis dan
     * diantrikan.
     *
     * @param array<string, mixed> $input data form: employee_ids, department_id, date_from, date_to, shift_id, override_holiday
     * @param DateTimeImmutable    $now   waktu penyimpanan
     *
     * @return ScheduleAssignResult hasil validasi dan penyimpanan
     *
     * Contoh: pegawai 5-6, 2026-12-01 s.d. 2026-12-02, shift 1, tanpa override
     * => 4 baris `source = manual` dan 4 pasangan antrian `schedule`.
     */
    public function assign(array $input, DateTimeImmutable $now): ScheduleAssignResult
    {
        $startDate = $this->parseDate($input['date_from'] ?? null);
        $endDate   = $this->parseDate($input['date_to'] ?? null);

        if ($startDate === false || $endDate === false) {
            return ScheduleAssignResult::InvalidDate;
        }

        if ($startDate > $endDate) {
            return ScheduleAssignResult::InvalidRange;
        }

        $start = new DateTimeImmutable($startDate);
        $end   = new DateTimeImmutable($endDate);

        if ((int) $start->diff($end)->days + 1 > self::MAX_RANGE_DAYS) {
            return ScheduleAssignResult::InvalidRange;
        }

        $dates = $this->dateRange($startDate, $endDate);

        $departmentId = $this->positiveInt($input['department_id'] ?? null);

        if ($departmentId !== null && ! $this->repository->departmentExists($departmentId)) {
            return ScheduleAssignResult::InvalidDepartment;
        }

        $shiftId = $this->parseShiftId($input['shift_id'] ?? null);

        if ($shiftId === false) {
            return ScheduleAssignResult::InvalidShift;
        }

        $isOverride    = $this->isChecked($input['override_holiday'] ?? null);
        $employeeIds   = $this->parseEmployeeIds($input['employee_ids'] ?? []);
        $employeeResult = $this->resolveEmployees($employeeIds, $departmentId);

        if ($employeeResult instanceof ScheduleAssignResult) {
            return $employeeResult;
        }

        $this->persist($employeeResult, $dates, $shiftId, $isOverride, $now);

        return ScheduleAssignResult::Saved;
    }

    /**
     * Memvalidasi dan melengkapi daftar pegawai yang akan ditugaskan.
     *
     * @param list<int> $employeeIds  ID pegawai dari form
     * @param int|null  $departmentId ID departemen untuk penugasan massal, atau null
     *
     * @return list<int>|ScheduleAssignResult daftar pegawai valid atau kegagalan
     */
    private function resolveEmployees(array $employeeIds, ?int $departmentId): array|ScheduleAssignResult
    {
        if ($employeeIds === []) {
            if ($departmentId === null) {
                return ScheduleAssignResult::EmptySelection;
            }

            $employeeIds = array_map(
                static fn (array $employee): int => (int) $employee['id'],
                $this->repository->findEmployeeOptions($departmentId),
            );

            return $employeeIds === [] ? ScheduleAssignResult::EmptySelection : $employeeIds;
        }

        $states = $this->repository->findEmployeeStates($employeeIds);

        foreach ($employeeIds as $employeeId) {
            $state = $states[$employeeId] ?? null;

            if ($state === null || $state['status'] !== 'active') {
                return ScheduleAssignResult::InvalidEmployee;
            }

            if ($departmentId !== null && $state['department_id'] !== $departmentId) {
                return ScheduleAssignResult::NotAllowed;
            }
        }

        return $employeeIds;
    }

    /**
     * Menerapkan shift default hari ke sel jadwal yang masih kosong pada satu bulan.
     *
     * Hanya sel tanpa baris jadwal yang diisi. Sel yang sudah berisi (termasuk
     * OFF manual/pola) tidak diubah. Tidak ada penulisan saat halaman dimuat;
     * method ini hanya dipanggil oleh aksi eksplisit admin/HR.
     *
     * Aturan bisnis: docs/PRD.md FR-PRC-1, docs/BUSINESS_RULES.md bagian 5.
     *
     * @param int|null          $departmentId ID departemen, atau null untuk semua
     * @param string            $month        bulan `Y-m`
     * @param DateTimeImmutable $now          waktu penyimpanan
     *
     * @return array{status: string, message: string, inserted: int, enqueued: int}
     */
    public function applyDefaults(?int $departmentId, string $month, DateTimeImmutable $now): array
    {
        $month = trim($month);
        $range = $this->resolveMonth($month, $now);
        // Aksi massal tidak boleh jatuh ke bulan berjalan bila input tidak valid.
        if ($month === '' || $range['month'] !== $month) {
            return ['status' => 'error', 'message' => 'Bulan yang diminta tidak valid.', 'inserted' => 0, 'enqueued' => 0];
        }

        $defaultByWeekday = $this->defaultShiftByWeekday();
        if ($defaultByWeekday === []) {
            return ['status' => 'error', 'message' => 'Belum ada shift aktif dengan hari default.', 'inserted' => 0, 'enqueued' => 0];
        }

        $employees = $this->repository->findEmployeesForGrid(
            $departmentId,
            $range['month_start'],
            $range['month_end'],
        );
        $employeeIds = array_map(static fn (array $employee): int => (int) $employee['id'], $employees);

        if ($employeeIds === []) {
            return ['status' => 'error', 'message' => 'Tidak ada pegawai aktif pada filter ini.', 'inserted' => 0, 'enqueued' => 0];
        }

        $existing = $this->repository->findScheduleRange($employeeIds, $range['month_start'], $range['month_end']);
        $existingByKey = [];
        foreach ($existing as $row) {
            $existingByKey[$this->pairKey((int) $row['employee_id'], (string) $row['work_date'])] = true;
        }

        $holidayScope   = $this->holidays->findHolidayScopeMap($range['month_start'], $range['month_end']);
        $globalHolidays = array_fill_keys($holidayScope['global'], true);
        $deptHolidays   = [];
        foreach ($holidayScope['by_department'] as $deptId => $dates) {
            $deptHolidays[(int) $deptId] = array_fill_keys($dates, true);
        }
        $deptByEmployee = [];
        foreach ($employees as $employee) {
            $deptByEmployee[(int) $employee['id']] = (int) ($employee['department_id'] ?? 0);
        }

        $timestamp = $now->format(self::DATETIME_FORMAT);
        $rows      = [];
        $pairs     = [];

        foreach ($employeeIds as $employeeId) {
            $empDeptId = $deptByEmployee[$employeeId] ?? 0;

            foreach ($range['days'] as $day) {
                $workDate = (string) $day['date'];
                $weekday  = (int) $day['weekday'];

                if (isset($existingByKey[$this->pairKey($employeeId, $workDate)])) {
                    continue;
                }

                $shiftId = $defaultByWeekday[$weekday] ?? null;
                if ($shiftId === null) {
                    continue;
                }

                // Jangan isi default pada tanggal libur berlaku; libur menang
                // kecuali override eksplisit (BUSINESS_RULES bagian 3 butir 2).
                $isHoliday = isset($globalHolidays[$workDate]) || isset($deptHolidays[$empDeptId][$workDate]);
                if ($isHoliday) {
                    continue;
                }

                $rows[] = [
                    'employee_id'      => $employeeId,
                    'work_date'        => $workDate,
                    'shift_id'         => $shiftId,
                    'override_holiday' => 0,
                    'source'           => self::SOURCE_MANUAL,
                    'created_at'       => $timestamp,
                    'updated_at'       => $timestamp,
                ];
                $pairs[] = [
                    'employee_id' => $employeeId,
                    'work_date'   => $workDate,
                ];
            }
        }

        if ($rows === []) {
            return [
                'status'   => 'noop',
                'message'  => 'Tidak ada sel kosong yang cocok dengan hari default.',
                'inserted' => 0,
                'enqueued' => 0,
            ];
        }

        $this->repository->upsertBatch($rows);
        $this->calculation->enqueueMany($pairs, CalculationService::REASON_SCHEDULE, $now);

        return [
            'status'   => 'saved',
            'message'  => 'Default hari diterapkan ke ' . count($rows) . ' sel kosong.',
            'inserted' => count($rows),
            'enqueued' => count($pairs),
        ];
    }

    /**
     * Menyusun peta hari ISO (1-7) ke ID shift default aktif.
     *
     * Jika terjadi konfigurasi bentrok (tidak semestinya setelah T-038), hari
     * yang bentrok dilewati agar tidak menulis jadwal ambigu.
     *
     * @return array<int, int> peta `weekday => shift_id`
     */
    private function defaultShiftByWeekday(): array
    {
        $map      = [];
        $conflict = [];

        foreach ($this->repository->findActiveShiftOptions() as $shift) {
            $days = (string) ($shift['default_days'] ?? '');
            if ($days === '') {
                continue;
            }

            $shiftId = (int) $shift['id'];
            $length  = strlen($days);

            for ($i = 0; $i < $length; $i++) {
                $digit = $days[$i];
                if ($digit < '1' || $digit > '7') {
                    continue;
                }

                $weekday = (int) $digit;
                if (isset($map[$weekday]) && $map[$weekday] !== $shiftId) {
                    $conflict[$weekday] = true;
                    unset($map[$weekday]);
                    continue;
                }

                if (! isset($conflict[$weekday])) {
                    $map[$weekday] = $shiftId;
                }
            }
        }

        return $map;
    }

    /**
     * Menulis sel yang berubah dan mengantrekan pasangan pegawai-tanggal.
     *
     * @param list<int>         $employeeIds ID pegawai yang sudah tervalidasi
     * @param list<string>      $dates       tanggal `Y-m-d` yang ditugaskan
     * @param int|null          $shiftId     ID shift, atau null untuk OFF
     * @param bool              $isOverride  true bila bekerja pada hari libur
     * @param DateTimeImmutable $now         waktu penyimpanan
     */
    private function persist(
        array $employeeIds,
        array $dates,
        ?int $shiftId,
        bool $isOverride,
        DateTimeImmutable $now,
    ): void {
        $existing = $this->repository->findScheduleRange(
            $employeeIds,
            $dates[0],
            $dates[count($dates) - 1],
        );
        $existingByKey = [];

        foreach ($existing as $row) {
            $existingByKey[$this->pairKey((int) $row['employee_id'], (string) $row['work_date'])] = $row;
        }

        $timestamp = $now->format(self::DATETIME_FORMAT);
        $rows      = [];
        $pairs     = [];

        foreach ($employeeIds as $employeeId) {
            foreach ($dates as $date) {
                $current = $existingByKey[$this->pairKey($employeeId, $date)] ?? null;

                if (! $this->isChanged($current, $shiftId, $isOverride)) {
                    continue;
                }

                $rows[] = [
                    'employee_id'      => $employeeId,
                    'work_date'        => $date,
                    'shift_id'         => $shiftId,
                    'override_holiday' => $isOverride ? 1 : 0,
                    'source'           => self::SOURCE_MANUAL,
                    'created_at'       => $timestamp,
                    'updated_at'       => $timestamp,
                ];
                $pairs[] = [
                    'employee_id' => $employeeId,
                    'work_date'   => $date,
                ];
            }
        }

        $this->repository->upsertBatch($rows);
        $this->calculation->enqueueMany($pairs, CalculationService::REASON_SCHEDULE, $now);
    }

    /**
     * Menentukan apakah nilai jadwal benar-benar berubah.
     *
     * Jadwal yang sebelumnya berasal dari pola tetap dianggap berubah saat
     * ditugaskan manual agar sumbernya menjadi `manual` dan tidak ditimpa
     * generator pada T-015.
     *
     * @param array<string, mixed>|null $current    baris jadwal lama, atau null bila belum ada
     * @param int|null                  $shiftId    ID shift baru, atau null untuk OFF
     * @param bool                      $isOverride status bekerja pada hari libur
     *
     * @return bool true bila sel perlu ditulis dan diantrikan
     */
    private function isChanged(?array $current, ?int $shiftId, bool $isOverride): bool
    {
        if ($current === null) {
            return true;
        }

        $currentShiftId = $current['shift_id'] === null ? null : (int) $current['shift_id'];

        return $currentShiftId !== $shiftId
            || (int) $current['override_holiday'] !== ($isOverride ? 1 : 0)
            || (string) $current['source'] !== self::SOURCE_MANUAL;
    }

    /**
     * Memetakan jadwal bulanan ke setiap pegawai dan setiap tanggal.
     *
     * @param list<array<string, mixed>>                                              $employees baris pegawai
     * @param list<array{day: int, date: string, weekday: int, weekday_label: string, is_weekend: bool}> $days      tanggal pada bulan
     * @param list<array<string, mixed>>                                              $schedules baris jadwal bulan itu
     *
     * @return list<array<string, mixed>> pegawai beserta `cells` berisi jadwal atau null
     */
    private function attachCells(array $employees, array $days, array $schedules): array
    {
        $byEmployee = [];

        foreach ($schedules as $row) {
            $byEmployee[(int) $row['employee_id']][(string) $row['work_date']] = [
                'shift_id'         => $row['shift_id'] === null ? null : (int) $row['shift_id'],
                'shift_code'       => $row['shift_code'] === null ? null : (string) $row['shift_code'],
                'shift_color'      => $row['shift_color'] === null ? null : (string) $row['shift_color'],
                'override_holiday' => (int) $row['override_holiday'] === 1,
                'source'           => (string) $row['source'],
            ];
        }

        return array_map(
            static function (array $employee) use ($byEmployee, $days): array {
                $employeeId = (int) $employee['id'];
                $cells      = [];

                foreach ($days as $day) {
                    $cells[$day['date']] = $byEmployee[$employeeId][$day['date']] ?? null;
                }

                return [
                    'id'              => $employeeId,
                    'employee_no'     => (string) $employee['employee_no'],
                    'name'            => (string) $employee['name'],
                    'department_id'   => (int) $employee['department_id'],
                    'department_code' => (string) ($employee['department_code'] ?? ''),
                    'department_name' => (string) ($employee['department_name'] ?? ''),
                    'cells'           => $cells,
                ];
            },
            $employees,
        );
    }

    /**
     * Mengurai bulan filter secara ketat, atau memakai bulan berjalan bila tidak valid.
     *
     * @param string            $month bulan `Y-m`, atau string kosong
     * @param DateTimeImmutable $now   waktu acuan
     *
     * @return array{
     *     month: string,
     *     month_start: string,
     *     month_end: string,
     *     previous_month: string,
     *     next_month: string,
     *     days: list<array{day: int, date: string, weekday: int, weekday_label: string, is_weekend: bool}>
     * }
     */
    private function resolveMonth(string $month, DateTimeImmutable $now): array
    {
        $normalized = trim($month);
        $start      = DateTimeImmutable::createFromFormat(self::MONTH_INPUT_FORMAT, $normalized . '-01');

        if (! $start instanceof DateTimeImmutable || $start->format(self::MONTH_FORMAT) !== $normalized) {
            $start = $now->setDate((int) $now->format('Y'), (int) $now->format('n'), 1);
        }

        $end      = $start->setDate((int) $start->format('Y'), (int) $start->format('n'), (int) $start->format('t'));
        $days     = [];
        $dayCount = (int) $start->format('t');

        for ($day = 1; $day <= $dayCount; $day++) {
            $date    = $start->setDate((int) $start->format('Y'), (int) $start->format('n'), $day);
            $weekday = (int) $date->format('N');
            $days[]  = [
                'day'           => $day,
                'date'          => $date->format(self::DATE_FORMAT),
                'weekday'       => $weekday,
                'weekday_label' => self::WEEKDAY_LABELS[$weekday],
                'is_weekend'    => $weekday >= 6,
            ];
        }

        return [
            'month'          => $start->format(self::MONTH_FORMAT),
            'month_start'    => $start->format(self::DATE_FORMAT),
            'month_end'      => $end->format(self::DATE_FORMAT),
            'previous_month' => $start->modify('-1 month')->format(self::MONTH_FORMAT),
            'next_month'     => $start->modify('+1 month')->format(self::MONTH_FORMAT),
            'days'           => $days,
        ];
    }

    /**
     * Mengurai tanggal secara ketat agar tanggal palsu seperti 2026-02-31 ditolak.
     *
     * @param mixed $value nilai tanggal dari form
     *
     * @return string|false tanggal `Y-m-d`, atau false bila tidak valid
     */
    private function parseDate(mixed $value): string|false
    {
        $text = trim((string) $value);
        $date = DateTimeImmutable::createFromFormat(self::DATE_INPUT_FORMAT, $text);

        if (! $date instanceof DateTimeImmutable || $date->format(self::DATE_FORMAT) !== $text) {
            return false;
        }

        return $date->format(self::DATE_FORMAT);
    }

    /**
     * Menyusun daftar tanggal inklusif dari awal sampai akhir.
     *
     * @param string $startDate tanggal awal `Y-m-d`
     * @param string $endDate   tanggal akhir `Y-m-d`
     *
     * @return list<string> tanggal berurutan
     */
    private function dateRange(string $startDate, string $endDate): array
    {
        $cursor = new DateTimeImmutable($startDate);
        $last   = new DateTimeImmutable($endDate);
        $dates  = [];

        while ($cursor <= $last) {
            $dates[] = $cursor->format(self::DATE_FORMAT);
            $cursor  = $cursor->modify('+1 day');
        }

        return $dates;
    }

    /**
     * Mengurai pilihan shift: kosong/`off` menjadi null, selain itu wajib aktif.
     *
     * @param mixed $value nilai shift dari form
     *
     * @return int|false|null ID shift, null untuk OFF, atau false bila tidak valid
     */
    private function parseShiftId(mixed $value): int|false|null
    {
        $text = trim((string) $value);

        if ($text === '' || $text === 'off') {
            return null;
        }

        $shiftId = $this->positiveInt($text);

        if ($shiftId === null || ! $this->repository->shiftExists($shiftId, true)) {
            return false;
        }

        return $shiftId;
    }

    /**
     * Mengubah nilai pegawai tunggal/array menjadi daftar ID unik yang positif.
     *
     * @param mixed $value nilai `employee_ids` dari form
     *
     * @return list<int> ID pegawai unik
     */
    private function parseEmployeeIds(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];
        $ids    = [];

        foreach ($values as $item) {
            $id = $this->positiveInt($item);

            if ($id !== null) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * Mengubah nilai opsional menjadi ID positif atau null.
     *
     * @param mixed $value nilai mentah dari form/database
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

    /**
     * Menentukan apakah checkbox override hari libur dicentang.
     *
     * @param mixed $value nilai checkbox dari form
     *
     * @return bool true bila dicentang
     */
    private function isChecked(mixed $value): bool
    {
        return in_array((string) $value, ['1', 'on', 'true'], true);
    }

    /**
     * Membuat kunci unik pasangan pegawai-tanggal.
     *
     * @param int    $employeeId ID pegawai
     * @param string $date       tanggal `Y-m-d`
     *
     * @return string kunci `employee|date`
     */
    private function pairKey(int $employeeId, string $date): string
    {
        return $employeeId . '|' . $date;
    }
}
