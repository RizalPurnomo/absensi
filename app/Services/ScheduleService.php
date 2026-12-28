<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Schedule\ScheduleAssignResult;
use App\Domain\Schedule\ScheduleImportResult;
use App\Libraries\Schedule\ScheduleImportPayload;
use App\Libraries\Spreadsheet\SimpleXlsx;
use App\Repositories\AttendanceDailyRepository;
use App\Repositories\HolidayRepository;
use App\Repositories\ScheduleRepository;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use RuntimeException;

/**
 * Use-case penjadwalan manual per pegawai per hari.
 *
 * Layer: Service. Menyusun grid bulanan, memvalidasi penugasan tunggal maupun
 * massal, menulis `schedules` secara idempoten, dan mengantrekan hari yang
 * benar-benar berubah. Query data dilakukan repository; controller hanya
 * meneruskan input tervalidasi.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-1, docs/BUSINESS_RULES.md §5, dan
 * docs/UI_REPORTS.md §7.3 (grid bulanan).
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

    /** Nama sheet utama pada template impor jadwal. */
    private const IMPORT_SHEET_NAME = 'Jadwal';

    /** Nama sheet referensi shift pada template impor jadwal. */
    private const IMPORT_REF_SHEET_NAME = 'Referensi Shift';

    /** Header kolom tetap pada template impor jadwal. */
    private const IMPORT_FIXED_HEADERS = ['employee_id', 'employee_no', 'nama'];

    /** Nilai sel (case-insensitive) yang berarti mengosongkan shift (OFF). */
    private const IMPORT_OFF_VALUES = ['OFF', 'KOSONG', 'LIBUR', '-'];

    /** Tanggal dasar sistem serial Excel 1900 (dengan koreksi bug tahun kabisat 1900). */
    private const EXCEL_EPOCH_DATE = '1899-12-30';

    /** Batas bawah serial tanggal Excel yang dianggap wajar sebagai header tanggal. */
    private const EXCEL_SERIAL_MIN = 20000;

    /** Batas atas serial tanggal Excel yang dianggap wajar sebagai header tanggal. */
    private const EXCEL_SERIAL_MAX = 80000;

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
     * @param BaseConnection<mixed, mixed> $db         koneksi database untuk transaksi impor
     * @param ScheduleRepository           $repository akses data jadwal, pegawai, dan shift
     * @param CalculationService           $calculation pengantre hitung ulang kehadiran
     * @param HolidayRepository            $holidays   sumber tanggal libur berlaku untuk header grid
     * @param AttendanceDailyRepository    $attendance sumber indikator kehadiran untuk grid
     */
    public function __construct(
        private readonly BaseConnection $db,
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
     * Membangun berkas template Excel jadwal untuk satu bulan dan departemen.
     *
     * Template berisi baris pegawai aktif yang masa kerjanya beririsan dengan
     * bulan terpilih, kolom tanggal pada bulan itu, serta sheet referensi kode
     * shift. Nilai sel diisi dari jadwal yang sudah ada agar admin dapat
     * mengubah (replace) lalu mengunggah kembali.
     *
     * Departemen wajib dipilih karena template selalu dibuat per divisi.
     *
     * Aturan bisnis: docs/PRD.md FR-PRC-1.
     *
     * @param int               $departmentId ID departemen (wajib > 0)
     * @param string            $month        bulan `Y-m`
     * @param DateTimeImmutable $now          waktu acuan saat bulan tidak valid
     *
     * @return array{path: string, filename: string, error?: string} path file sementara dan nama unduhan
     *
     * Contoh: buildImportTemplate(1, '2026-12', $now) => file template-jadwal-2026-12-dept-1.xlsx.
     */
    public function buildImportTemplate(int $departmentId, string $month, DateTimeImmutable $now): array
    {
        $month = trim($month);
        $range = $this->resolveMonth($month, $now);
        if ($month === '' || $range['month'] !== $month) {
            return ['path' => '', 'filename' => '', 'error' => 'Bulan template tidak valid (format YYYY-MM).'];
        }

        if ($departmentId <= 0 || ! $this->repository->departmentExists($departmentId)) {
            return ['path' => '', 'filename' => '', 'error' => 'Departemen wajib dipilih dan harus terdaftar.'];
        }

        $employees   = $this->repository->findEmployeesForGrid($departmentId, $range['month_start'], $range['month_end']);
        $employeeIds = array_map(static fn (array $employee): int => (int) $employee['id'], $employees);
        $schedules   = $this->repository->findScheduleRange($employeeIds, $range['month_start'], $range['month_end']);

        $dateHeaders = array_map(static fn (array $day): string => (string) $day['date'], $range['days']);
        $path        = $this->writeImportTemplateFile($departmentId, $range['month'], $dateHeaders, $employees, $schedules);
        $filename = 'template-jadwal-' . $range['month'] . '-dept-' . $departmentId . '.xlsx';

        return ['path' => $path, 'filename' => $filename];
    }

    /**
     * Menulis berkas XLSX template (sheet Jadwal + sheet Referensi Shift) ke folder sementara.
     *
     * @param int               $departmentId ID departemen (wajib > 0)
     * @param string            $month        bulan `Y-m` pada sheet Jadwal
     * @param list<string>      $dateHeaders  daftar tanggal kolom `Y-m-d`
     * @param list<array<string, mixed>> $employees baris pegawai aktif
     * @param list<array<string, mixed>> $schedules baris jadwal existing pada bulan tersebut
     *
     * @return string path file sementara `.xlsx`
     */
    private function writeImportTemplateFile(int $departmentId, string $month, array $dateHeaders, array $employees, array $schedules): string
    {
        $existingByPair = [];
        foreach ($schedules as $row) {
            $code = $row['shift_code'] === null ? 'OFF' : (string) $row['shift_code'];
            $existingByPair[$this->pairKey((int) $row['employee_id'], (string) $row['work_date'])] = $code;
        }

        $dataRows = [
            ['Bulan', $month],
            ['Departemen ID', $departmentId],
            ['Petunjuk', 'Isi sel tanggal dengan kode shift atau OFF. Sel kosong = tidak diubah. Sel terisi mengganti (replace) jadwal lama. Jangan ubah employee_id.'],
            [],
            array_merge(self::IMPORT_FIXED_HEADERS, $dateHeaders),
        ];

        foreach ($employees as $employee) {
            $employeeId = (int) $employee['id'];
            $row        = [(string) $employeeId, (string) ($employee['employee_no'] ?? ''), (string) ($employee['name'] ?? '')];
            foreach ($dateHeaders as $date) {
                $row[] = $existingByPair[$this->pairKey($employeeId, $date)] ?? '';
            }
            $dataRows[] = $row;
        }

        $widths = array_merge([12, 16, 28], array_fill(0, count($dateHeaders), 11));

        return SimpleXlsx::write([
            ['name' => self::IMPORT_SHEET_NAME, 'rows' => $dataRows, 'columnWidths' => $widths],
            ['name' => self::IMPORT_REF_SHEET_NAME, 'rows' => $this->templateShiftReferenceRows(), 'columnWidths' => [14, 24, 14, 12, 14, 36]],
        ]);
    }

    /**
     * Menyusun baris referensi kode shift aktif dan OFF untuk sheet kedua template.
     *
     * @return list<list<string>> baris tabel referensi shift
     */
    private function templateShiftReferenceRows(): array
    {
        $rows = [
            ['Kode Shift', 'Nama', 'Jam', 'Warna', 'Hari Default', 'Keterangan'],
            ['OFF', 'Libur/Kosong', '-', '', '', 'Mengosongkan shift (OFF) pada sel yang sudah memiliki baris jadwal'],
        ];

        foreach ($this->repository->findActiveShiftOptions() as $shift) {
            $start = $this->formatTimeValue($shift['start_time'] ?? null);
            $end   = $this->formatTimeValue($shift['end_time'] ?? null);
            $rows[] = [
                (string) ($shift['code'] ?? ''),
                (string) ($shift['name'] ?? ''),
                $start !== '' && $end !== '' ? $start . '-' . $end : '-',
                (string) ($shift['color'] ?? ''),
                (string) ($shift['default_days'] ?? ''),
                'Shift aktif',
            ];
        }

        return $rows;
    }

    /**
     * Mengimpor jadwal dari berkas template Excel.
     *
     * Hanya sel yang nilainya berbeda dari jadwal saat ini yang ditulis.
     * Nilai kosong dilewati (tidak mengubah sel). Nilai `OFF`/`KOSONG`/
     * `LIBUR` mengosongkan shift. Sel yang sudah terisi dapat di-replace.
     * Jika tanggal adalah libur berlaku dan nilai non-OFF dipilih, impor
     * menolak sel tersebut kecuali `override_holiday` dicentang pada form.
     * Metadata `Bulan` dan `Departemen ID` (bila ada di atas header) harus cocok
     * dengan bulan dan departemen tujuan. Penulisan `schedules` dan enqueue
     * `calculation_queue` dibungkus dalam satu transaksi database.
     *
     * Aturan bisnis: docs/PRD.md FR-PRC-1, docs/BUSINESS_RULES.md §3 dan §5.
     *
     * @param string            $filePath        path file XLSX yang diunggah
     * @param int               $departmentId    departemen tujuan impor (wajib > 0)
     * @param string            $month           bulan target `Y-m`
     * @param bool              $overrideHoliday izinkan isi shift non-OFF pada tanggal libur
     * @param DateTimeImmutable $now             waktu penyimpanan
     *
     * @return ScheduleImportResult ringkasan hasil impor
     *
     * Contoh: importExcel($path, 1, '2026-12', false, $now) dengan 3 sel baru valid => applied=3.
     */
    public function importExcel(string $filePath, int $departmentId, string $month, bool $overrideHoliday, DateTimeImmutable $now): ScheduleImportResult
    {
        $month = trim($month);
        $range = $this->resolveMonth($month, $now);
        if ($month === '' || $range['month'] !== $month) {
            return $this->importFailure('Bulan impor tidak valid (format YYYY-MM).');
        }

        if ($departmentId <= 0 || ! $this->repository->departmentExists($departmentId)) {
            return $this->importFailure('Departemen tujuan impor wajib dipilih dan harus terdaftar.');
        }

        try {
            $payload = $this->parseImportPayload($filePath, $departmentId, $range['month']);
        } catch (RuntimeException $exception) {
            return $this->importFailure($exception->getMessage());
        }

        $allowedById = $this->indexImportEmployees(
            $this->repository->findEmployeesForGrid($departmentId, $range['month_start'], $range['month_end']),
        );

        $employeeIds = $this->collectImportEmployeeIds($payload->rows, $allowedById);
        $existing    = $this->repository->findScheduleRange($employeeIds, $range['month_start'], $range['month_end']);

        $summary = $this->applyImportRows(
            $payload->rows,
            $payload->dates,
            $allowedById,
            $this->existingByPairKey($existing),
            $overrideHoliday,
            $now,
            $range['month_start'],
            $range['month_end'],
        );

        if ($summary['rows'] !== []) {
            $this->db->transStart();
            $this->repository->upsertBatch($summary['rows']);
            $this->calculation->enqueueMany($summary['pairs'], CalculationService::REASON_SCHEDULE, $now);
            $this->db->transComplete();
        }

        return new ScheduleImportResult($summary['applied'], $summary['skipped'], $summary['errors']);
    }

    /**
     * Membuat objek hasil impor untuk kegagalan tingkat file/bulan/departemen.
     *
     * @param string $message pesan kesalahan tingkat file/bulan/departemen
     *
     * @return ScheduleImportResult hasil dengan `applied = 0` dan satu error
     */
    private function importFailure(string $message): ScheduleImportResult
    {
        return new ScheduleImportResult(0, 0, [['line' => 0, 'employee' => '-', 'date' => '-', 'message' => $message]]);
    }

    /**
     * Memetakan daftar pegawai yang boleh diimpor berdasarkan ID pegawai.
     *
     * @param list<array<string, mixed>> $employees hasil `findEmployeesForGrid` (hanya aktif & beririsan bulan)
     *
     * @return array<int, array<string, mixed>> peta `id` => baris pegawai
     */
    private function indexImportEmployees(array $employees): array
    {
        $indexed = [];
        foreach ($employees as $employee) {
            $indexed[(int) $employee['id']] = $employee;
        }

        return $indexed;
    }

    /**
     * Mengumpulkan ID pegawai valid yang muncul di file untuk mengambil jadwal existing.
     *
     * @param list<array{line: int, employee_id: int|null, employee_no: string, name: string, values: array<string, string>}> $rows       baris impor
     * @param array<int, array<string, mixed>>                                                                             $allowedById peta pegawai yang diizinkan
     *
     * @return list<int> ID pegawai unik
     */
    private function collectImportEmployeeIds(array $rows, array $allowedById): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = $row['employee_id'];
            if ($id !== null && isset($allowedById[$id])) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * Mengindeks baris jadwal existing berdasarkan kunci `employee_id|work_date`.
     *
     * @param list<array<string, mixed>> $existing baris dari `findScheduleRange`
     *
     * @return array<string, array<string, mixed>> peta pasangan => baris jadwal
     */
    private function existingByPairKey(array $existing): array
    {
        $map = [];
        foreach ($existing as $row) {
            $map[$this->pairKey((int) $row['employee_id'], (string) $row['work_date'])] = $row;
        }

        return $map;
    }

    /**
     * Memproses seluruh baris impor menjadi daftar upsert, antrian, hitungan, dan error.
     *
     * Tidak menyentuh database; murni mengumpulkan perubahan yang valid.
     *
     * @param list<array{line: int, employee_id: int|null, employee_no: string, name: string, values: array<string, string>}> $rows            baris impor
     * @param list<string>                                                                                                  $dates          tanggal kolom `Y-m-d`
     * @param array<int, array<string, mixed>>                                                                              $allowedById    peta pegawai aktif departemen
     * @param array<string, array<string, mixed>>                                                                           $existingByKey  peta jadwal existing
     * @param bool                                                                                                          $overrideHoliday flag izin isi shift pada libur
     * @param DateTimeImmutable                                                                                             $now            waktu proses
     * @param string                                                                                                        $monthStart     tanggal awal bulan `Y-m-d`
     * @param string                                                                                                        $monthEnd       tanggal akhir bulan `Y-m-d`
     *
     * @return array{rows: list<array<string, mixed>>, pairs: list<array{employee_id: int, work_date: string}>, applied: int, skipped: int, errors: list<array{line: int, employee: string, date: string, message: string}>}
     */
    private function applyImportRows(array $rows, array $dates, array $allowedById, array $existingByKey, bool $overrideHoliday, DateTimeImmutable $now, string $monthStart, string $monthEnd): array
    {
        $holidayLookup = $this->importHolidayLookup($monthStart, $monthEnd);
        $shiftMap      = $this->activeShiftIdByCode();
        $timestamp     = $now->format(self::DATETIME_FORMAT);
        $result        = ['rows' => [], 'pairs' => [], 'applied' => 0, 'skipped' => 0, 'errors' => []];

        foreach ($rows as $row) {
            $label = trim($row['employee_no'] . ' ' . $row['name']);
            $label = $label !== '' ? $label : '-';
            $employeeId = $row['employee_id'];

            if ($employeeId === null || ! isset($allowedById[$employeeId])) {
                $result['errors'][] = [
                    'line'     => $row['line'],
                    'employee' => $label,
                    'date'     => '-',
                    'message'  => $employeeId === null
                        ? 'employee_id kosong atau bukan angka positif.'
                        : 'Pegawai tidak ditemukan, nonaktif, tidak bekerja pada bulan ini, atau berada di luar departemen impor.',
                ];
                continue;
            }

            $empDeptId = (int) ($allowedById[$employeeId]['department_id'] ?? 0);
            foreach ($dates as $date) {
                $key      = $this->pairKey($employeeId, $date);
                $decision = $this->evaluateImportCell(
                    $row['values'][$date] ?? '',
                    $existingByKey[$key] ?? null,
                    $shiftMap,
                    isset($holidayLookup[0][$date]) || isset($holidayLookup[$empDeptId][$date]),
                    $overrideHoliday,
                );

                if ($decision['outcome'] === 'empty') {
                    continue;
                }
                if ($decision['outcome'] === 'skip') {
                    $result['skipped']++;
                    continue;
                }
                if ($decision['outcome'] === 'error') {
                    $result['errors'][] = ['line' => $row['line'], 'employee' => $label, 'date' => $date, 'message' => $decision['message']];
                    continue;
                }

                $result['rows'][] = [
                    'employee_id'      => $employeeId,
                    'work_date'        => $date,
                    'shift_id'         => $decision['shift_id'],
                    'override_holiday' => $decision['override_holiday'] ? 1 : 0,
                    'source'           => self::SOURCE_MANUAL,
                    'created_at'       => $timestamp,
                    'updated_at'       => $timestamp,
                ];
                $result['pairs'][]    = ['employee_id' => $employeeId, 'work_date' => $date];
                $existingByKey[$key]  = [
                    'shift_id'         => $decision['shift_id'],
                    'override_holiday' => $decision['override_holiday'] ? 1 : 0,
                    'source'           => self::SOURCE_MANUAL,
                ];
                $result['applied']++;
            }
        }

        return $result;
    }

    /**
     * Menentukan tindakan untuk satu sel impor: kosong, dilewati, error, atau tulis.
     *
     * Aturan bisnis: docs/PRD.md FR-PRC-1 (sel kosong tidak mengubah, OFF mengosongkan,
     * shift pada hari libur memerlukan `override_holiday`).
     *
     * @param string                    $rawValue     nilai mentah sel dari file
     * @param array<string, mixed>|null $current      baris jadwal existing, atau null bila belum ada
     * @param array<string, int>        $shiftMap     peta kode shift aktif (UPPERCASE) => shift_id
     * @param bool                      $isHoliday    apakah tanggal termasuk libur berlaku bagi pegawai
     * @param bool                      $overrideHoliday flag izin bekerja pada tanggal libur
     *
     * @return array{outcome: 'empty'|'skip'|'error'|'write', shift_id: int|null, override_holiday: bool, message: string}
     *
     * Contoh: evaluateImportCell('PAGI', null, ['PAGI' => 2], false, false) => outcome 'write', shift_id 2.
     */
    private function evaluateImportCell(string $rawValue, ?array $current, array $shiftMap, bool $isHoliday, bool $overrideHoliday): array
    {
        $value = trim($rawValue);
        if ($value === '') {
            return ['outcome' => 'empty', 'shift_id' => null, 'override_holiday' => false, 'message' => ''];
        }

        $normalized = strtoupper($value);
        $isOff      = in_array($normalized, self::IMPORT_OFF_VALUES, true);
        $shiftId    = $isOff ? null : ($shiftMap[$normalized] ?? null);

        if (! $isOff && $shiftId === null) {
            return ['outcome' => 'error', 'shift_id' => null, 'override_holiday' => false, 'message' => 'Kode shift "' . $value . '" tidak dikenal atau nonaktif.'];
        }

        $isOverride = false;
        if ($isHoliday && $shiftId !== null) {
            if (! $overrideHoliday) {
                return ['outcome' => 'error', 'shift_id' => null, 'override_holiday' => false, 'message' => 'Tanggal libur: centang "Override libur" untuk mengisi shift non-OFF, atau isi OFF.'];
            }
            $isOverride = true;
        }

        if (($current === null && $shiftId === null) || ! $this->isChanged($current, $shiftId, $isOverride)) {
            return ['outcome' => 'skip', 'shift_id' => $shiftId, 'override_holiday' => $isOverride, 'message' => ''];
        }

        return ['outcome' => 'write', 'shift_id' => $shiftId, 'override_holiday' => $isOverride, 'message' => ''];
    }

    /**
     * Menyusun peta tanggal libur berdasarkan lingkup (0 = global, selain itu ID departemen).
     *
     * @param string $monthStart tanggal awal `Y-m-d`
     * @param string $monthEnd   tanggal akhir `Y-m-d`
     *
     * @return array<int, array<string, true>> peta `departemen_id|0` => set tanggal libur
     */
    private function importHolidayLookup(string $monthStart, string $monthEnd): array
    {
        $scope  = $this->holidays->findHolidayScopeMap($monthStart, $monthEnd);
        $lookup = [0 => array_fill_keys($scope['global'], true)];

        foreach ($scope['by_department'] as $deptId => $dates) {
            $lookup[(int) $deptId] = array_fill_keys($dates, true);
        }

        return $lookup;
    }

    /**
     * Membaca dan memvalidasi struktur serta metadata template Excel impor jadwal.
     *
     * Metadata `Bulan` dan `Departemen ID` bersifat opsional (bila pengguna
     * menghapus baris catatan di atas header), tetapi bila ada nilainya wajib
     * cocok dengan bulan dan departemen tujuan impor.
     *
     * @param string $filePath    path file XLSX
     * @param int    $departmentId departemen tujuan impor
     * @param string $month       bulan tujuan impor `Y-m` yang sudah tervalidasi
     *
     * @return ScheduleImportPayload payload terurai
     *
     * @throws RuntimeException bila struktur file, metadata, atau kolom tanggal tidak sesuai
     */
    private function parseImportPayload(string $filePath, int $departmentId, string $month): ScheduleImportPayload
    {
        $matrix = SimpleXlsx::readFirstSheet($filePath);
        if ($matrix === []) {
            throw new RuntimeException('Berkas Excel kosong.');
        }

        [$headerIndex, $header] = $this->locateImportHeader($matrix);
        $colIndex               = $this->indexImportColumns($header);
        $meta                   = $this->readImportMetadata($matrix, $headerIndex);
        $this->assertImportMetadataMatches($meta, $month, $departmentId);

        $dateColumns = $this->extractImportDateColumns($header, $month);

        return new ScheduleImportPayload(
            $month,
            $meta['department_id'],
            array_keys($dateColumns),
            $this->parseImportDataRows($matrix, $headerIndex, $colIndex, $dateColumns),
        );
    }

    /**
     * Menemukan baris header (`employee_id` dan `nama`) pada matriks sheet.
     *
     * @param list<list<string|null>> $matrix isi sheet pertama
     *
     * @return array{0: int, 1: list<string>} indeks baris header (0-based) dan daftar nama kolom lowercase
     *
     * @throws RuntimeException bila header tidak ditemukan dalam 50 baris pertama
     */
    private function locateImportHeader(array $matrix): array
    {
        $limit = min(count($matrix), 50);
        for ($i = 0; $i < $limit; $i++) {
            $normalized = [];
            foreach ($matrix[$i] as $value) {
                $normalized[] = strtolower(trim((string) ($value ?? '')));
            }
            if (in_array('employee_id', $normalized, true) && in_array('nama', $normalized, true)) {
                return [$i, $normalized];
            }
        }

        throw new RuntimeException('Header template (employee_id, employee_no, nama, tanggal) tidak ditemukan. Gunakan template unduhan dari halaman Jadwal.');
    }

    /**
     * Mengindeks nama kolom header ke posisi kolomnya dan memastikan kolom wajib ada.
     *
     * @param list<string> $header nama kolom header lowercase
     *
     * @return array<string, int> peta nama kolom => indeks kolom 0-based
     *
     * @throws RuntimeException bila kolom tetap wajib tidak lengkap
     */
    private function indexImportColumns(array $header): array
    {
        $colIndex = [];
        foreach ($header as $index => $name) {
            if ($name !== '') {
                $colIndex[$name] = $index;
            }
        }

        foreach (self::IMPORT_FIXED_HEADERS as $required) {
            if (! isset($colIndex[$required])) {
                throw new RuntimeException('Kolom wajib "' . $required . '" tidak ditemukan pada template.');
            }
        }

        return $colIndex;
    }

    /**
     * Membaca baris metadata (`Bulan`, `Departemen ID`) di atas baris header.
     *
     * @param list<list<string|null>> $matrix      isi sheet pertama
     * @param int                     $headerIndex indeks baris header (0-based)
     *
     * @return array{month: string|null, department_id: int|null} metadata yang ditemukan
     */
    private function readImportMetadata(array $matrix, int $headerIndex): array
    {
        $meta = ['month' => null, 'department_id' => null];
        for ($i = 0; $i < $headerIndex; $i++) {
            $label = strtolower(trim((string) ($matrix[$i][0] ?? '')));
            $value = trim((string) ($matrix[$i][1] ?? ''));
            if ($value === '') {
                continue;
            }
            if ($label === 'bulan') {
                $meta['month'] = $this->normalizeImportMonth($value) ?? $value;
            } elseif ($label === 'departemen id') {
                $meta['department_id'] = ctype_digit($value) ? (int) $value : -1;
            }
        }

        return $meta;
    }

    /**
     * Mengubah nilai metadata `Bulan` menjadi format `Y-m` bila dikenali.
     *
     * Menerima `YYYY-MM`, tanggal penuh `YYYY-MM-DD`, atau serial tanggal Excel
     * (bila Excel mengubah isi sel bulan menjadi tipe tanggal otomatis).
     *
     * @param string $raw nilai mentah sel bulan
     *
     * @return string|null bulan `Y-m`, atau null bila tidak dapat dikenali
     *
     * Contoh: normalizeImportMonth('2026-12-01') => '2026-12'.
     */
    private function normalizeImportMonth(string $raw): ?string
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $raw) === 1) {
            return $raw;
        }

        $date = $this->normalizeImportDate($raw);
        if ($date !== null) {
            return substr($date, 0, 7);
        }

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])-\d{2}$/', $raw) === 1) {
            return substr($raw, 0, 7);
        }

        return null;
    }

    /**
     * Memastikan metadata bulan dan departemen pada file sesuai tujuan impor.
     *
     * @param array{month: string|null, department_id: int|null} $meta        metadata dari file
     * @param string                                             $month       bulan tujuan `Y-m`
     * @param int                                                $departmentId departemen tujuan
     *
     * @return void
     *
     * @throws RuntimeException bila metadata tidak cocok dengan pilihan form
     */
    private function assertImportMetadataMatches(array $meta, string $month, int $departmentId): void
    {
        if ($meta['month'] !== null && $meta['month'] !== '' && $meta['month'] !== $month) {
            throw new RuntimeException('Bulan pada file template (' . $meta['month'] . ') tidak sesuai bulan tujuan impor (' . $month . ').');
        }

        if ($meta['department_id'] !== null && $meta['department_id'] !== $departmentId) {
            if ($meta['department_id'] <= 0) {
                throw new RuntimeException('Isi sel Departemen ID pada template tidak valid. Silakan unduh ulang template departemen tujuan.');
            }

            throw new RuntimeException('Template ini dibuat untuk Departemen ID ' . $meta['department_id'] . ', bukan departemen tujuan (' . $departmentId . '). Silakan unduh template departemen yang sesuai.');
        }
    }

    /**
     * Mengekstrak pasangan `tanggal Y-m-d => indeks kolom` untuk bulan target.
     *
     * @param list<string> $header nama kolom header lowercase
     * @param string       $month  bulan tujuan `Y-m`
     *
     * @return array<string, int> peta tanggal `Y-m-d` => indeks kolom 0-based
     *
     * @throws RuntimeException bila tidak ada satu pun kolom tanggal pada bulan target
     */
    private function extractImportDateColumns(array $header, string $month): array
    {
        $columns = [];
        foreach ($header as $index => $name) {
            $date = $this->normalizeImportDate($name);
            if ($date !== null && substr($date, 0, 7) === $month) {
                $columns[$date] = $index;
            }
        }

        if ($columns === []) {
            throw new RuntimeException('Kolom tanggal untuk bulan ' . $month . ' tidak ditemukan. Pastikan header tanggal berformat YYYY-MM-DD dan sesuai bulan impor.');
        }

        ksort($columns);

        return $columns;
    }

    /**
     * Mengubah teks header menjadi tanggal `Y-m-d` valid bila memungkinkan.
     *
     * Mendukung format `YYYY-MM-DD` maupun angka serial tanggal bawaan Excel
     * (ketika pengguna mengubah format sel header tanggal menjadi Date).
     *
     * @param string $raw nilai header mentah
     *
     * @return string|null tanggal `Y-m-d`, atau null bila bukan tanggal valid
     *
     * Contoh: normalizeImportDate('2026-12-01') => '2026-12-01'; serial 46357 => '2026-12-01'.
     */
    private function normalizeImportDate(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat(self::DATE_INPUT_FORMAT, $raw);
        if ($date instanceof DateTimeImmutable && $date->format(self::DATE_FORMAT) === $raw) {
            return $raw;
        }

        if (preg_match('/^\d+(\.0+)?$/', $raw) === 1) {
            $serial = (int) $raw;
            if ($serial >= self::EXCEL_SERIAL_MIN && $serial <= self::EXCEL_SERIAL_MAX) {
                $epoch    = new DateTimeImmutable(self::EXCEL_EPOCH_DATE);
                $modified = $epoch->modify('+' . $serial . ' days');

                return $modified->format(self::DATE_FORMAT);
            }
        }

        return null;
    }

    /**
     * Mengurai baris data pegawai setelah baris header menjadi struktur payload.
     *
     * Baris yang seluruh selnya kosong dilewati. Nomor baris Excel dihitung dari 1.
     *
     * @param list<list<string|null>> $matrix      isi sheet pertama
     * @param int                     $headerIndex indeks baris header (0-based)
     * @param array<string, int>      $colIndex    indeks kolom `employee_id`/`employee_no`/`nama`
     * @param array<string, int>      $dateColumns peta tanggal `Y-m-d` => indeks kolom
     *
     * @return list<array{line: int, employee_id: int|null, employee_no: string, name: string, values: array<string, string>}> baris data terurai
     */
    private function parseImportDataRows(array $matrix, int $headerIndex, array $colIndex, array $dateColumns): array
    {
        $rows  = [];
        $count = count($matrix);
        for ($r = $headerIndex + 1; $r < $count; $r++) {
            $raw = $matrix[$r];
            if ($this->isImportRowBlank($raw)) {
                continue;
            }

            $employeeIdRaw = trim((string) ($raw[$colIndex['employee_id']] ?? ''));
            $employeeId    = ctype_digit($employeeIdRaw) && (int) $employeeIdRaw > 0 ? (int) $employeeIdRaw : null;
            $values        = [];
            foreach ($dateColumns as $date => $col) {
                $values[$date] = trim((string) ($raw[$col] ?? ''));
            }

            $rows[] = [
                'line'        => $r + 1,
                'employee_id' => $employeeId,
                'employee_no' => trim((string) ($raw[$colIndex['employee_no']] ?? '')),
                'name'        => trim((string) ($raw[$colIndex['nama']] ?? '')),
                'values'      => $values,
            ];
        }

        return $rows;
    }

    /**
     * Memeriksa apakah baris matriks tidak memiliki isi sama sekali.
     *
     * @param list<string|null> $row satu baris sel
     *
     * @return bool true bila semua sel kosong
     */
    private function isImportRowBlank(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim($value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Menyusun peta kode shift aktif (uppercase) ke ID.
     *
     * @return array<string, int> peta kode => id
     */
    private function activeShiftIdByCode(): array
    {
        $map = [];
        foreach ($this->repository->findActiveShiftOptions() as $shift) {
            $code = strtoupper(trim((string) ($shift['code'] ?? '')));
            if ($code !== '') {
                $map[$code] = (int) $shift['id'];
            }
        }

        return $map;
    }

    /**
     * Memformat nilai jam dari DB/array menjadi HH:MM untuk template.
     *
     * @param mixed $value nilai jam
     *
     * @return string jam HH:MM atau string kosong
     */
    private function formatTimeValue(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return '';
        }

        $value = trim($value);
        if (preg_match('/^(\d{2}:\d{2})/', $value, $m) === 1) {
            return $m[1];
        }

        return $value;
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
