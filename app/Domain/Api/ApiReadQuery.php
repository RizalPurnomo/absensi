<?php

declare(strict_types=1);

namespace App\Domain\Api;

use App\Domain\Attendance\PeriodRange;

/**
 * Filter dan paginasi yang sudah divalidasi untuk endpoint baca API.
 *
 * Layer: Domain. Seluruh aturan masukan (format tanggal, batas 31 hari,
 * batas paginasi, tipe filter) dipusatkan di sini agar controller tetap tipis
 * dan validasi dapat diuji tanpa database.
 *
 * Aturan bisnis: docs/API.md bagian 2–3 dan docs/UI_REPORTS.md bagian 7.4.
 */
final readonly class ApiReadQuery
{
    /** Jumlah baris bawaan per halaman. */
    public const DEFAULT_PER_PAGE = 100;

    /** Jumlah baris maksimum per halaman. */
    public const MAX_PER_PAGE = 500;

    /** Panjang maksimum PIN mengikuti kolom `employees.pin` dan `raw_logs.pin`. */
    private const MAX_PIN_LENGTH = 20;

    /** Panjang maksimum nomor pegawai mengikuti kolom `employees.employee_no`. */
    private const MAX_EMPLOYEE_NO_LENGTH = 30;

    /**
     * @param PeriodRange|null   $range          rentang tanggal wajib, atau null untuk endpoint tanpa periode
     * @param list<int>          $employeeIds    daftar ID pegawai unik, atau kosong untuk semua
     * @param list<string>       $employeeNos    daftar nomor pegawai unik, atau kosong untuk semua
     * @param list<string>       $pins           daftar PIN unik, atau kosong untuk semua
     * @param int|null           $departmentId   ID departemen, atau null untuk semua
     * @param string             $status         status kehadiran untuk Attendance Report, atau kosong
     * @param string             $employeeStatus status pegawai untuk endpoint master, atau kosong
     * @param int                $page           nomor halaman (mulai 1)
     * @param int                $perPage        jumlah baris per halaman (1–500)
     */
    public function __construct(
        public ?PeriodRange $range,
        public array $employeeIds,
        public array $employeeNos,
        public array $pins,
        public ?int $departmentId,
        public string $status,
        public string $employeeStatus,
        public int $page,
        public int $perPage,
    ) {
    }

    /**
     * Memvalidasi dan menormalkan parameter query mentah untuk satu endpoint.
     *
     * @param array<string, mixed> $raw      parameter query dari request
     * @param ApiReadEndpoint      $endpoint endpoint yang dipanggil
     *
     * @return self parameter yang sudah dinormalkan
     *
     * @throws ApiValidationException bila ada field yang tidak sah
     *
     * Contoh: start_date=2026-12-01, end_date=2026-12-31 => PeriodRange 31 hari.
     */
    public static function fromArray(array $raw, ApiReadEndpoint $endpoint): self
    {
        $errors = [];

        $range          = $endpoint->requiresDateRange() ? self::parseDateRange($raw, $errors) : null;
        $page           = self::parsePositiveInt($raw, 'page', 1, 1, PHP_INT_MAX, $errors) ?? 1;
        $perPage        = self::parsePositiveInt($raw, 'per_page', self::DEFAULT_PER_PAGE, 1, self::MAX_PER_PAGE, $errors)
            ?? self::DEFAULT_PER_PAGE;
        $departmentId   = self::parsePositiveInt($raw, 'department_id', null, 1, PHP_INT_MAX, $errors);
        $employeeIds    = self::parseEmployeeIds($raw, $errors);
        $employeeNos    = self::parseEmployeeNos($raw, $errors);
        $pins           = self::parsePins($raw, $errors);

        // Tolak kombinasi filter pegawai yang ambigu agar klien tidak salah asumsi.
        // employee_no adalah kunci bisnis; gunakan salah satu bentuk filter.
        if ($employeeNos !== [] && $employeeIds !== []) {
            $errors['employee_nos'] = 'Gunakan salah satu: employee_nos atau employee_ids, bukan keduanya.';
        }

        if ($employeeNos !== [] && $pins !== []) {
            $errors['employee_nos'] = 'Gunakan salah satu: employee_nos atau pins, bukan keduanya.';
        }

        $withStatusEnum = $endpoint === ApiReadEndpoint::AttendanceReport
            || $endpoint === ApiReadEndpoint::Employees;
        $allowedStatus  = $withStatusEnum ? $endpoint->allowedStatuses() : [];
        $status         = $endpoint === ApiReadEndpoint::AttendanceReport
            ? self::parseEnum($raw, 'status', $allowedStatus, $errors)
            : '';
        $employeeStatus = $endpoint === ApiReadEndpoint::Employees
            ? self::parseEnum($raw, 'status', $allowedStatus, $errors)
            : '';

        if ($errors !== []) {
            throw new ApiValidationException($errors);
        }

        return new self($range, $employeeIds, $employeeNos, $pins, $departmentId, $status, $employeeStatus, $page, $perPage);
    }

    /**
     * Memvalidasi pasangan `start_date` dan `end_date` menjadi rentang sah.
     *
     * @param array<string, mixed> $raw    parameter query
     * @param array<string, string> $errors kumpulan error per field (diubah langsung)
     *
     * @return PeriodRange|null rentang valid, atau null bila ada error
     */
    private static function parseDateRange(array $raw, array &$errors): ?PeriodRange
    {
        $start = self::parseRequiredDate($raw, 'start_date', $errors);
        $end   = self::parseRequiredDate($raw, 'end_date', $errors);

        if ($start === null || $end === null) {
            return null;
        }

        $range = PeriodRange::fromStrings($start, $end);

        if ($range === null) {
            $errors['end_date'] = 'start_date <= end_date dan rentang maksimal ' . PeriodRange::MAX_DAYS . ' hari.';

            return null;
        }

        return $range;
    }

    /**
     * Memvalidasi satu tanggal wajib berformat `Y-m-d`.
     *
     * @param array<string, mixed> $raw    parameter query
     * @param string               $field  nama field tanggal
     * @param array<string, string> $errors kumpulan error per field (diubah langsung)
     *
     * @return string|null tanggal terpangkas, atau null bila tidak sah
     */
    private static function parseRequiredDate(array $raw, string $field, array &$errors): ?string
    {
        $value = $raw[$field] ?? null;

        if (! is_string($value) || trim($value) === '') {
            $errors[$field] = 'Wajib diisi dengan format Y-m-d.';

            return null;
        }

        $text = trim($value);

        if (PeriodRange::fromStrings($text, $text) === null) {
            $errors[$field] = 'Format Y-m-d tidak sah.';

            return null;
        }

        return $text;
    }

    /**
     * Memvalidasi satu bilangan bulat opsional dalam batas tertentu.
     *
     * @param array<string, mixed> $raw       parameter query
     * @param string               $field     nama field
     * @param int|null             $default   nilai bawaan bila field tidak diisi
     * @param int                  $min       nilai minimum inklusif
     * @param int                  $max       nilai maksimum inklusif
     * @param array<string, string> $errors    kumpulan error per field (diubah langsung)
     *
     * @return int|null nilai sah, atau null bila tidak diisi/tidak sah
     */
    private static function parsePositiveInt(
        array $raw,
        string $field,
        ?int $default,
        int $min,
        int $max,
        array &$errors,
    ): ?int {
        if (! isset($raw[$field])) {
            return $default;
        }

        $value = $raw[$field];
        $valid = is_int($value) || (is_string($value) && ctype_digit(trim($value)));

        if (! $valid) {
            $errors[$field] = 'Harus berupa bilangan bulat positif.';

            return null;
        }

        $number = (int) $value;

        if ($number < $min || $number > $max) {
            $errors[$field] = 'Nilai harus antara ' . $min . ' dan ' . $max . '.';

            return null;
        }

        return $number;
    }

    /**
     * Memvalidasi daftar ID pegawai dari satu nilai atau array.
     *
     * @param array<string, mixed> $raw    parameter query
     * @param array<string, string> $errors kumpulan error per field (diubah langsung)
     *
     * @return list<int> ID unik positif, atau kosong bila tidak diisi
     */
    private static function parseEmployeeIds(array $raw, array &$errors): array
    {
        if (! isset($raw['employee_ids'])) {
            return [];
        }

        $items = is_array($raw['employee_ids']) ? $raw['employee_ids'] : [$raw['employee_ids']];
        $ids   = [];

        foreach ($items as $item) {
            $isValid = is_int($item) || (is_string($item) && ctype_digit(trim($item)));

            if (! $isValid || (int) $item <= 0) {
                $errors['employee_ids'] = 'Harus berupa daftar ID pegawai bilangan bulat positif.';

                return [];
            }

            $ids[(int) $item] = true;
        }

        return array_keys($ids);
    }

    /**
     * Memvalidasi daftar nomor pegawai dari satu nilai atau array.
     *
     * Menerima `employee_nos` (array atau nilai tunggal) dan alias `employee_no`
     * agar klien kepegawaian dapat memfilter langsung dengan kunci bisnisnya.
     *
     * @param array<string, mixed> $raw    parameter query
     * @param array<string, string> $errors kumpulan error per field (diubah langsung)
     *
     * @return list<string> nomor pegawai unik terpangkas, atau kosong bila tidak diisi
     */
    private static function parseEmployeeNos(array $raw, array &$errors): array
    {
        $key = isset($raw['employee_nos']) ? 'employee_nos' : (isset($raw['employee_no']) ? 'employee_no' : null);

        if ($key === null) {
            return [];
        }

        $items = is_array($raw[$key]) ? $raw[$key] : [$raw[$key]];
        $nos   = [];

        foreach ($items as $item) {
            if (! is_string($item) && ! is_int($item)) {
                $errors['employee_nos'] = 'Harus berupa daftar nomor pegawai berupa teks.';

                return [];
            }

            $no = trim((string) $item);

            if ($no === '' || strlen($no) > self::MAX_EMPLOYEE_NO_LENGTH) {
                $errors['employee_nos'] = 'Nomor pegawai wajib diisi dan maksimal ' . self::MAX_EMPLOYEE_NO_LENGTH . ' karakter.';

                return [];
            }

            $nos[] = $no;
        }

        return array_values(array_unique($nos));
    }

    /**
     * Memvalidasi daftar PIN mesin dari satu nilai atau array.
     *
     * @param array<string, mixed> $raw    parameter query
     * @param array<string, string> $errors kumpulan error per field (diubah langsung)
     *
     * @return list<string> PIN unik terpangkas, atau kosong bila tidak diisi
     */
    private static function parsePins(array $raw, array &$errors): array
    {
        if (! isset($raw['pins'])) {
            return [];
        }

        $items = is_array($raw['pins']) ? $raw['pins'] : [$raw['pins']];
        $pins  = [];

        foreach ($items as $item) {
            if (! is_string($item)) {
                $errors['pins'] = 'Harus berupa daftar PIN berupa teks.';

                return [];
            }

            $pin = trim($item);

            if ($pin === '' || strlen($pin) > self::MAX_PIN_LENGTH) {
                $errors['pins'] = 'PIN wajib diisi dan maksimal ' . self::MAX_PIN_LENGTH . ' karakter.';

                return [];
            }

            $pins[] = $pin;
        }

        return array_values(array_unique($pins));
    }

    /**
     * Memvalidasi satu field enum opsional.
     *
     * @param array<string, mixed> $raw     parameter query
     * @param string               $field   nama field
     * @param list<string>         $allowed daftar nilai yang diizinkan
     * @param array<string, string> $errors  kumpulan error per field (diubah langsung)
     *
     * @return string nilai sah, atau string kosong bila tidak diisi
     */
    private static function parseEnum(array $raw, string $field, array $allowed, array &$errors): string
    {
        if (! isset($raw[$field])) {
            return '';
        }

        $value = is_string($raw[$field]) ? trim($raw[$field]) : '';

        if (! in_array($value, $allowed, true)) {
            $errors[$field] = 'Nilai tidak dikenal. Gunakan: ' . implode(', ', $allowed) . '.';

            return '';
        }

        return $value;
    }
}
