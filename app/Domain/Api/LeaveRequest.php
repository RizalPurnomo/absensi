<?php

declare(strict_types=1);

namespace App\Domain\Api;

use DateTimeImmutable;

/**
 * Pengajuan cuti dari aplikasi ecuti yang sudah divalidasi (T-045).
 *
 * Layer: Domain. Menyimpan aturan format masukan `POST /api/v1/leaves`
 * (termasuk izin parsial satu hari) agar controller tetap tipis dan validasi
 * dapat diuji tanpa database.
 *
 * Aturan bisnis: docs/API.md bagian 4.1 dan docs/BUSINESS_RULES.md bagian 5.
 */
final readonly class LeaveRequest
{
    /** Penanda sumber untuk seluruh baris yang berasal dari aplikasi ecuti. */
    public const SOURCE = 'ecuti';

    /** Kode jenis exception bawaan bila `leave_type` tidak diisi. */
    public const DEFAULT_LEAVE_TYPE = 'CUTI';

    /** Panjang maksimum `external_id` mengikuti kolom `employee_exceptions.external_id`. */
    private const MAX_EXTERNAL_ID_LENGTH = 64;

    /** Panjang maksimum `employee_no` mengikuti kolom `employees.employee_no`. */
    private const MAX_EMPLOYEE_NO_LENGTH = 30;

    /** Panjang maksimum `leave_type` mengikuti kolom `exception_types.code`. */
    private const MAX_LEAVE_TYPE_LENGTH = 20;

    /** Panjang maksimum alasan mengikuti kolom `employee_exceptions.reason`. */
    private const MAX_REASON_LENGTH = 255;

    /** Format tanggal ketat `Y-m-d`. */
    private const DATE_FORMAT = '!Y-m-d';

    /** Format jam ketat `H:i`. */
    private const TIME_FORMAT = '!H:i';

    /**
     * @param string      $externalId ID unik pengajuan di ecuti
     * @param string      $employeeNo nomor pegawai (`employees.employee_no`)
     * @param string      $startDate  tanggal mulai `Y-m-d`
     * @param string      $endDate    tanggal selesai `Y-m-d`
     * @param string|null $startTime  jam mulai izin parsial `H:i`, atau null untuk seharian
     * @param string|null $endTime    jam selesai izin parsial `H:i`, atau null untuk seharian
     * @param string      $reason     alasan cuti
     * @param string      $leaveType  kode `exception_types.code`
     */
    public function __construct(
        public string $externalId,
        public string $employeeNo,
        public string $startDate,
        public string $endDate,
        public ?string $startTime,
        public ?string $endTime,
        public string $reason,
        public string $leaveType,
    ) {
    }

    /**
     * Memvalidasi dan menormalkan isi body `POST /api/v1/leaves`.
     *
     * @param array<string, mixed> $raw body JSON mentah
     *
     * @return self permintaan yang sudah dinormalkan
     *
     * @throws ApiValidationException bila ada field wajib/format yang tidak sah
     *
     * Contoh: start_date=2026-12-21, end_date=2026-12-23 tanpa jam => cuti seharian 3 hari.
     */
    public static function fromArray(array $raw): self
    {
        $errors     = [];
        $externalId = self::parseRequiredText($raw, 'external_id', self::MAX_EXTERNAL_ID_LENGTH, $errors);
        $employeeNo = self::parseRequiredText($raw, 'employee_no', self::MAX_EMPLOYEE_NO_LENGTH, $errors);
        $startDate  = self::parseRequiredDate($raw, 'start_date', $errors);
        $endDate    = self::parseRequiredDate($raw, 'end_date', $errors);
        $reason     = self::parseRequiredText($raw, 'reason', self::MAX_REASON_LENGTH, $errors);
        $leaveType  = self::parseOptionalText($raw, 'leave_type', self::MAX_LEAVE_TYPE_LENGTH, $errors)
            ?? self::DEFAULT_LEAVE_TYPE;
        $partial    = self::parsePartial($raw, $startDate, $endDate, $errors);

        if ($startDate !== null && $endDate !== null && $startDate > $endDate) {
            $errors['end_date'] = 'Harus sama dengan atau setelah start_date.';
        }

        if ($errors !== []) {
            throw new ApiValidationException($errors);
        }

        return new self(
            $externalId,
            $employeeNo,
            $startDate,
            $endDate,
            $partial['start_time'],
            $partial['end_time'],
            $reason,
            $leaveType,
        );
    }

    /**
     * Mengambil teks wajib yang dipangkas dan tidak melebihi batas panjang.
     *
     * @param array<string, mixed> $raw       body permintaan
     * @param string               $field     nama field
     * @param int                  $maxLength panjang maksimum karakter
     * @param array<string, string> $errors    kumpulan error per field (diubah langsung)
     *
     * @return string|null nilai terpangkas, atau null bila tidak sah
     */
    private static function parseRequiredText(array $raw, string $field, int $maxLength, array &$errors): ?string
    {
        $value = $raw[$field] ?? null;

        if (! is_string($value) || trim($value) === '') {
            $errors[$field] = 'Wajib diisi.';

            return null;
        }

        $text = trim($value);

        if (mb_strlen($text) > $maxLength) {
            $errors[$field] = 'Maksimal ' . $maxLength . ' karakter.';

            return null;
        }

        return $text;
    }

    /**
     * Mengambil teks opsional yang dipangkas bila diisi.
     *
     * @param array<string, mixed> $raw       body permintaan
     * @param string               $field     nama field
     * @param int                  $maxLength panjang maksimum karakter
     * @param array<string, string> $errors    kumpulan error per field (diubah langsung)
     *
     * @return string|null nilai terpangkas, atau null bila kosong/tidak sah
     */
    private static function parseOptionalText(array $raw, string $field, int $maxLength, array &$errors): ?string
    {
        $value = $raw[$field] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            $errors[$field] = 'Harus berupa teks.';

            return null;
        }

        $text = trim($value);

        if ($text === '') {
            return null;
        }

        if (mb_strlen($text) > $maxLength) {
            $errors[$field] = 'Maksimal ' . $maxLength . ' karakter.';

            return null;
        }

        return $text;
    }

    /**
     * Memvalidasi satu tanggal wajib berformat `Y-m-d`.
     *
     * @param array<string, mixed> $raw    body permintaan
     * @param string               $field  nama field
     * @param array<string, string> $errors kumpulan error per field (diubah langsung)
     *
     * @return string|null tanggal `Y-m-d`, atau null bila tidak sah
     */
    private static function parseRequiredDate(array $raw, string $field, array &$errors): ?string
    {
        $value = $raw[$field] ?? null;

        if (! is_string($value) || trim($value) === '') {
            $errors[$field] = 'Wajib diisi dengan format Y-m-d.';

            return null;
        }

        $text = trim($value);
        $date = DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $text);

        if (! $date instanceof DateTimeImmutable || $date->format('Y-m-d') !== $text) {
            $errors[$field] = 'Format Y-m-d tidak sah.';

            return null;
        }

        return $text;
    }

    /**
     * Memvalidasi pasangan jam izin parsial.
     *
     * Aturan bisnis: kedua jam diisi atau keduanya kosong, hanya untuk satu
     * hari, dan jam selesai lebih besar dari jam mulai.
     *
     * @param array<string, mixed> $raw       body permintaan
     * @param string|null          $startDate tanggal mulai yang sudah divalidasi
     * @param string|null          $endDate   tanggal selesai yang sudah divalidasi
     * @param array<string, string> $errors    kumpulan error per field (diubah langsung)
     *
     * @return array{start_time: string|null, end_time: string|null} pasangan jam
     */
    private static function parsePartial(array $raw, ?string $startDate, ?string $endDate, array &$errors): array
    {
        $startText = self::parseOptionalText($raw, 'start_time', 5, $errors);
        $endText   = self::parseOptionalText($raw, 'end_time', 5, $errors);

        if ($startText === null && $endText === null) {
            return ['start_time' => null, 'end_time' => null];
        }

        if ($startText === null) {
            $errors['start_time'] = 'Wajib diisi bila end_time diisi.';

            return ['start_time' => null, 'end_time' => null];
        }

        if ($endText === null) {
            $errors['end_time'] = 'Wajib diisi bila start_time diisi.';

            return ['start_time' => null, 'end_time' => null];
        }

        $startTime = self::parseTime($startText);
        $endTime   = self::parseTime($endText);

        if ($startTime === null) {
            $errors['start_time'] = 'Format H:i tidak sah.';
        }

        if ($endTime === null) {
            $errors['end_time'] = 'Format H:i tidak sah.';
        }

        if ($startDate !== null && $endDate !== null && $startDate !== $endDate) {
            $errors['end_date'] = 'Izin parsial hanya sah bila start_date = end_date.';
        }

        if ($startTime !== null && $endTime !== null && $startTime >= $endTime) {
            $errors['end_time'] = 'Harus lebih besar dari start_time.';
        }

        return ['start_time' => $startTime, 'end_time' => $endTime];
    }

    /**
     * Mengurai jam ketat berformat `H:i`.
     *
     * @param string $value nilai jam yang sudah dipangkas
     *
     * @return string|null jam `H:i`, atau null bila tidak sah
     */
    private static function parseTime(string $value): ?string
    {
        $time = DateTimeImmutable::createFromFormat(self::TIME_FORMAT, $value);

        return $time instanceof DateTimeImmutable && $time->format('H:i') === $value ? $value : null;
    }
}
