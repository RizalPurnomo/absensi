<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\EmployeeException\EmployeeExceptionDeleteResult;
use App\Domain\EmployeeException\EmployeeExceptionSaveResult;
use App\Domain\EmployeeException\EmployeeExceptionStatusResult;
use App\Repositories\EmployeeExceptionRepository;
use DateTimeImmutable;

/**
 * Use-case pengajuan dan approval exception pegawai.
 *
 * Layer: Service. Controller hanya meneruskan input tervalidasi; aturan
 * tanggal, exception parsial hanya untuk satu hari, larangan tumpang tindih
 * dengan exception approved lain, pembatasan departemen supervisor, dan
 * pemicu hitung ulang berada di sini. Query data dilakukan repository.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5, docs/BUSINESS_RULES.md bagian 5, dan
 * docs/TASKS.md T-013.
 */
final class EmployeeExceptionService
{
    /** Format penyimpanan kolom DATETIME. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** Format masukan tanggal yang ketat. */
    private const DATE_INPUT_FORMAT = '!Y-m-d';

    /** Format keluaran tanggal setelah diurai. */
    private const DATE_OUTPUT_FORMAT = 'Y-m-d';

    /** Format masukan jam yang ketat (tanpa detik). */
    private const TIME_INPUT_FORMAT = '!H:i';

    /** Format keluaran jam setelah diurai. */
    private const TIME_OUTPUT_FORMAT = 'H:i';

    /** Batas panjang kolom `employee_exceptions.reason`. */
    private const MAX_REASON_LENGTH = 255;

    /** Status pengajuan yang menunggu keputusan. */
    public const STATUS_PENDING = 'pending';

    /** Status pengajuan yang sudah disetujui. */
    public const STATUS_APPROVED = 'approved';

    /** Status pengajuan yang ditolak. */
    public const STATUS_REJECTED = 'rejected';

    /**
     * @param EmployeeExceptionRepository $repository  akses data pengajuan exception
     * @param CalculationService          $calculation pengantre hitung ulang kehadiran
     */
    public function __construct(
        private readonly EmployeeExceptionRepository $repository,
        private readonly CalculationService $calculation,
    ) {
    }

    /**
     * Mengambil satu halaman pengajuan beserta filter.
     *
     * Nomor halaman dirapikan agar `?page=999` tidak menampilkan halaman kosong.
     *
     * @param string   $search       kata kunci nomor pegawai, nama, atau alasan
     * @param int      $typeId       ID jenis exception, atau 0 untuk semua
     * @param string   $status       status pengajuan, atau string kosong
     * @param int|null $departmentId ID departemen (dipaksa untuk supervisor), atau null
     * @param int      $page         nomor halaman mulai 1
     * @param int      $perPage      jumlah baris per halaman
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function list(
        string $search,
        int $typeId,
        string $status,
        ?int $departmentId,
        int $page,
        int $perPage,
    ): array {
        $perPage   = max(1, $perPage);
        $total     = $this->repository->countAll($search, $typeId, $status, $departmentId);
        $pageCount = max(1, (int) ceil($total / $perPage));
        $page      = min(max(1, $page), $pageCount);

        return [
            'items'   => $this->repository->findPage(
                $search,
                $typeId,
                $status,
                $departmentId,
                $perPage,
                ($page - 1) * $perPage,
            ),
            'total'   => $total,
            'page'    => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Mencari satu pengajuan, dengan pembatasan departemen bila diisi.
     *
     * @param int      $id                 ID pengajuan
     * @param int|null $scopeDepartmentId ID departemen supervisor, atau null untuk admin/HR
     *
     * @return array<string, mixed>|null baris pengajuan, atau null bila tidak ada/di luar wewenang
     */
    public function find(int $id, ?int $scopeDepartmentId): ?array
    {
        $row = $this->repository->findById($id);

        if ($row === null) {
            return null;
        }

        if ($scopeDepartmentId !== null && (int) $row['department_id'] !== $scopeDepartmentId) {
            return null;
        }

        return $row;
    }

    /**
     * Mengambil pilihan pegawai aktif untuk form pengajuan.
     *
     * @param int|null $departmentId      ID departemen supervisor, atau null untuk semua
     * @param int|null $includeEmployeeId ID pegawai yang tetap ditampilkan saat mengubah
     *
     * @return list<array<string, mixed>> pilihan pegawai
     */
    public function employeeOptions(?int $departmentId, ?int $includeEmployeeId = null): array
    {
        return $this->repository->findEmployeeOptions($departmentId, $includeEmployeeId);
    }

    /**
     * Mengambil pilihan jenis exception aktif untuk form pengajuan.
     *
     * @param int|null $includeTypeId ID jenis yang tetap ditampilkan saat mengubah
     *
     * @return list<array<string, mixed>> pilihan jenis exception
     */
    public function typeOptions(?int $includeTypeId = null): array
    {
        return $this->repository->findTypeOptions($includeTypeId);
    }

    /**
     * Mengambil pilihan departemen untuk filter daftar admin/HR.
     *
     * @return list<array<string, mixed>> pilihan departemen
     */
    public function departmentOptions(): array
    {
        return $this->repository->findDepartmentOptions();
    }

    /**
     * Membuat pengajuan exception baru berstatus pending.
     *
     * Aturan bisnis: pengajuan seharian boleh beberapa hari; pengajuan parsial
     * hanya untuk satu hari dan tidak boleh bertumpang tindih dengan exception
     * approved lain milik pegawai yang sama.
     *
     * @param array<string, mixed> $input             data form pengajuan
     * @param int|null             $scopeDepartmentId ID departemen supervisor, atau null
     * @param DateTimeImmutable    $now               waktu penyimpanan
     *
     * @return EmployeeExceptionSaveResult hasil penyimpanan
     *
     * Contoh: pegawai 5, jenis 1, 2026-12-01 s.d. 2026-12-02 tanpa jam => Saved (pending).
     */
    public function create(
        array $input,
        ?int $scopeDepartmentId,
        DateTimeImmutable $now,
    ): EmployeeExceptionSaveResult {
        return $this->persist(null, $input, $scopeDepartmentId, $now);
    }

    /**
     * Mengubah pengajuan dan mengantrekan ulang hari terdampak bila sudah approved.
     *
     * Tanggal/pegawai lama dan baru sama-sama diantrikan agar status kehadiran
     * lama tidak tertinggal saat pengajuan dipindah.
     *
     * @param int                  $id                ID pengajuan
     * @param array<string, mixed> $input             data form
     * @param int|null             $scopeDepartmentId ID departemen supervisor, atau null
     * @param DateTimeImmutable    $now               waktu penyimpanan
     *
     * @return EmployeeExceptionSaveResult hasil perubahan
     */
    public function update(
        int $id,
        array $input,
        ?int $scopeDepartmentId,
        DateTimeImmutable $now,
    ): EmployeeExceptionSaveResult {
        $existing = $this->find($id, $scopeDepartmentId);

        if ($existing === null) {
            return EmployeeExceptionSaveResult::NotFound;
        }

        $result = $this->persist($id, $input, $scopeDepartmentId, $now);

        if ($result !== EmployeeExceptionSaveResult::Saved) {
            return $result;
        }

        $updated = $this->repository->findById($id);

        if ((string) $existing['status'] === self::STATUS_APPROVED) {
            $this->enqueueExisting($existing, $now);
        }

        if ($updated !== null && (string) $updated['status'] === self::STATUS_APPROVED) {
            $this->enqueueExisting($updated, $now);
        }

        return EmployeeExceptionSaveResult::Saved;
    }

    /**
     * Menyetujui pengajuan lalu mengantrekan seluruh hari terdampak.
     *
     * Aturan bisnis: pengajuan yang bertumpang tindih dengan exception approved
     * lain milik pegawai yang sama tidak boleh disetujui.
     *
     * @param int               $id                ID pengajuan
     * @param int               $approverId        ID pengguna yang menyetujui
     * @param int|null          $scopeDepartmentId ID departemen supervisor, atau null
     * @param DateTimeImmutable $now               waktu approval
     *
     * @return EmployeeExceptionStatusResult hasil approval
     */
    public function approve(
        int $id,
        int $approverId,
        ?int $scopeDepartmentId,
        DateTimeImmutable $now,
    ): EmployeeExceptionStatusResult {
        $existing = $this->find($id, $scopeDepartmentId);

        if ($existing === null) {
            return EmployeeExceptionStatusResult::NotFound;
        }

        if ((string) $existing['status'] === self::STATUS_APPROVED) {
            return EmployeeExceptionStatusResult::Updated;
        }

        if ($this->overlapsApproved($existing, $id)) {
            return EmployeeExceptionStatusResult::Overlap;
        }

        $this->repository->updateStatus(
            $id,
            self::STATUS_APPROVED,
            $approverId,
            $now->format(self::DATETIME_FORMAT),
            $now->format(self::DATETIME_FORMAT),
        );
        $this->enqueueExisting($existing, $now);

        return EmployeeExceptionStatusResult::Updated;
    }

    /**
     * Menolak pengajuan dan mengantrekan ulang bila sebelumnya sudah approved.
     *
     * @param int               $id                ID pengajuan
     * @param int|null          $scopeDepartmentId ID departemen supervisor, atau null
     * @param DateTimeImmutable $now               waktu penolakan
     *
     * @return EmployeeExceptionStatusResult hasil penolakan
     */
    public function reject(
        int $id,
        ?int $scopeDepartmentId,
        DateTimeImmutable $now,
    ): EmployeeExceptionStatusResult {
        $existing = $this->find($id, $scopeDepartmentId);

        if ($existing === null) {
            return EmployeeExceptionStatusResult::NotFound;
        }

        if ((string) $existing['status'] === self::STATUS_REJECTED) {
            return EmployeeExceptionStatusResult::Updated;
        }

        $wasApproved = (string) $existing['status'] === self::STATUS_APPROVED;

        $this->repository->updateStatus(
            $id,
            self::STATUS_REJECTED,
            null,
            null,
            $now->format(self::DATETIME_FORMAT),
        );

        if ($wasApproved) {
            $this->enqueueExisting($existing, $now);
        }

        return EmployeeExceptionStatusResult::Updated;
    }

    /**
     * Menghapus pengajuan dan mengantrekan ulang bila statusnya approved.
     *
     * @param int               $id                ID pengajuan
     * @param int|null          $scopeDepartmentId ID departemen supervisor, atau null
     * @param DateTimeImmutable $now               waktu penghapusan
     *
     * @return EmployeeExceptionDeleteResult hasil penghapusan
     */
    public function delete(
        int $id,
        ?int $scopeDepartmentId,
        DateTimeImmutable $now,
    ): EmployeeExceptionDeleteResult {
        $existing = $this->find($id, $scopeDepartmentId);

        if ($existing === null) {
            return EmployeeExceptionDeleteResult::NotFound;
        }

        $this->repository->delete($id);

        if ((string) $existing['status'] === self::STATUS_APPROVED) {
            $this->enqueueExisting($existing, $now);
        }

        return EmployeeExceptionDeleteResult::Deleted;
    }

    /**
     * Memvalidasi input lalu menyimpan pengajuan baru atau perubahan.
     *
     * @param int|null             $id                ID yang diubah, atau null untuk membuat baru
     * @param array<string, mixed> $input             data form
     * @param int|null             $scopeDepartmentId ID departemen supervisor, atau null
     * @param DateTimeImmutable    $now               waktu penyimpanan
     *
     * @return EmployeeExceptionSaveResult hasil validasi dan penyimpanan
     */
    private function persist(
        ?int $id,
        array $input,
        ?int $scopeDepartmentId,
        DateTimeImmutable $now,
    ): EmployeeExceptionSaveResult {
        $employeeId = $this->positiveInt($input['employee_id'] ?? null);

        if ($employeeId === null) {
            return EmployeeExceptionSaveResult::InvalidEmployee;
        }

        $employeeDepartment = $this->repository->findEmployeeDepartment($employeeId);

        if ($employeeDepartment === null) {
            return EmployeeExceptionSaveResult::InvalidEmployee;
        }

        if ($scopeDepartmentId !== null && $employeeDepartment !== $scopeDepartmentId) {
            return EmployeeExceptionSaveResult::NotAllowed;
        }

        $typeId = $this->positiveInt($input['exception_type_id'] ?? null);

        if ($typeId === null || ! $this->repository->typeExists($typeId, true)) {
            return EmployeeExceptionSaveResult::InvalidType;
        }

        $startDate = $this->parseDate($input['start_date'] ?? null);
        $endDate   = $this->parseDate($input['end_date'] ?? null);

        if ($startDate === false || $endDate === false) {
            return EmployeeExceptionSaveResult::InvalidDate;
        }

        if ($startDate > $endDate) {
            return EmployeeExceptionSaveResult::InvalidRange;
        }

        $partial = $this->parsePartial($input, $startDate, $endDate);

        if ($partial === false) {
            return EmployeeExceptionSaveResult::InvalidPartial;
        }

        $reason = trim((string) ($input['reason'] ?? ''));

        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            return EmployeeExceptionSaveResult::InvalidReason;
        }

        if ($this->hasApprovedOverlap($employeeId, $startDate, $endDate, $partial, $id)) {
            return EmployeeExceptionSaveResult::Overlap;
        }

        $data = [
            'employee_id'       => $employeeId,
            'exception_type_id' => $typeId,
            'start_date'        => $startDate,
            'end_date'          => $endDate,
            'start_time'        => $partial['start_time'],
            'end_time'          => $partial['end_time'],
            'reason'            => $reason === '' ? null : $reason,
        ];

        if ($id === null) {
            $this->repository->insert($data + [
                'status'      => self::STATUS_PENDING,
                'approved_by' => null,
                'approved_at' => null,
                'created_at'  => $now->format(self::DATETIME_FORMAT),
            ]);

            return EmployeeExceptionSaveResult::Saved;
        }

        $this->repository->update($id, $data + ['updated_at' => $now->format(self::DATETIME_FORMAT)]);

        return EmployeeExceptionSaveResult::Saved;
    }

    /**
     * Mengurai pasangan jam parsial.
     *
     * Aturan bisnis: kedua jam harus diisi atau keduanya kosong; bila diisi,
     * tanggal mulai dan selesai wajib sama serta jam selesai lebih besar dari
     * jam mulai.
     *
     * @param array<string, mixed> $input     data form
     * @param string               $startDate tanggal mulai `Y-m-d`
     * @param string               $endDate   tanggal selesai `Y-m-d`
     *
     * @return array{start_time: string|null, end_time: string|null}|false pasangan jam, atau false bila tidak sah
     */
    private function parsePartial(array $input, string $startDate, string $endDate): array|false
    {
        $startText = trim((string) ($input['start_time'] ?? ''));
        $endText   = trim((string) ($input['end_time'] ?? ''));

        if ($startText === '' && $endText === '') {
            return ['start_time' => null, 'end_time' => null];
        }

        if ($startText === '' || $endText === '') {
            return false;
        }

        $startTime = $this->parseTime($startText);
        $endTime   = $this->parseTime($endText);

        if ($startTime === false || $endTime === false) {
            return false;
        }

        if ($startDate !== $endDate) {
            return false;
        }

        if ($this->timeToMinutes($startTime) >= $this->timeToMinutes($endTime)) {
            return false;
        }

        return ['start_time' => $startTime, 'end_time' => $endTime];
    }

    /**
     * Memeriksa irisan dengan exception approved lain milik pegawai yang sama.
     *
     * @param int                                  $employeeId ID pegawai
     * @param string                               $startDate  tanggal mulai baru
     * @param string                               $endDate    tanggal selesai baru
     * @param array{start_time: string|null, end_time: string|null} $partial jam parsial baru
     * @param int|null                             $excludeId  ID pengajuan yang sedang diubah
     *
     * @return bool true bila bertumpang tindih
     */
    private function hasApprovedOverlap(
        int $employeeId,
        string $startDate,
        string $endDate,
        array $partial,
        ?int $excludeId,
    ): bool {
        $rows = $this->repository->findApprovedOverlaps($employeeId, $startDate, $endDate, $excludeId);

        foreach ($rows as $row) {
            $existingStartDate = (string) $row['start_date'];
            $existingEndDate   = (string) $row['end_date'];
            $existingStartTime = is_string($row['start_time'] ?? null) ? $row['start_time'] : null;
            $existingEndTime   = is_string($row['end_time'] ?? null) ? $row['end_time'] : null;

            $existingIsFullDay = $existingStartDate !== $existingEndDate
                || $existingStartTime === null
                || $existingEndTime === null;

            if ($existingIsFullDay || $partial['start_time'] === null || $partial['end_time'] === null) {
                return true;
            }

            $existingStart = $this->timeToMinutes($existingStartTime);
            $existingEnd   = $this->timeToMinutes($existingEndTime);
            $newStart      = $this->timeToMinutes($partial['start_time']);
            $newEnd        = $this->timeToMinutes($partial['end_time']);

            if ($newStart < $existingEnd && $newEnd > $existingStart) {
                return true;
            }
        }

        return false;
    }

    /**
     * Memeriksa tumpang tindih pengajuan dengan exception approved lain.
     *
     * @param array<string, mixed> $row baris pengajuan yang akan disetujui
     * @param int                  $id  ID pengajuan yang dikecualikan
     *
     * @return bool true bila bertumpang tindih dengan exception approved lain
     */
    private function overlapsApproved(array $row, int $id): bool
    {
        $partial = [
            'start_time' => is_string($row['start_time'] ?? null) ? $row['start_time'] : null,
            'end_time'   => is_string($row['end_time'] ?? null) ? $row['end_time'] : null,
        ];

        return $this->hasApprovedOverlap(
            (int) $row['employee_id'],
            (string) $row['start_date'],
            (string) $row['end_date'],
            $partial,
            $id,
        );
    }

    /**
     * Mengantrekan seluruh tanggal pada pengajuan yang diberikan.
     *
     * @param array<string, mixed> $row baris pengajuan
     * @param DateTimeImmutable    $now waktu penambahan antrian
     */
    private function enqueueExisting(array $row, DateTimeImmutable $now): void
    {
        $pairs = $this->dateRangePairs(
            (int) $row['employee_id'],
            (string) $row['start_date'],
            (string) $row['end_date'],
        );

        $this->calculation->enqueueMany($pairs, CalculationService::REASON_EXCEPTION, $now);
    }

    /**
     * Menyusun pasangan pegawai-tanggal untuk seluruh rentang inklusif.
     *
     * @param int    $employeeId ID pegawai
     * @param string $startDate  tanggal mulai `Y-m-d`
     * @param string $endDate    tanggal selesai `Y-m-d`
     *
     * @return list<array{employee_id: int, work_date: string}> pasangan unik
     */
    private function dateRangePairs(int $employeeId, string $startDate, string $endDate): array
    {
        $cursor = DateTimeImmutable::createFromFormat(self::DATE_INPUT_FORMAT, $startDate);
        $stop   = DateTimeImmutable::createFromFormat(self::DATE_INPUT_FORMAT, $endDate);

        if (! $cursor instanceof DateTimeImmutable || ! $stop instanceof DateTimeImmutable) {
            return [];
        }

        $pairs = [];

        while ($cursor <= $stop) {
            $pairs[] = [
                'employee_id' => $employeeId,
                'work_date'   => $cursor->format(self::DATE_OUTPUT_FORMAT),
            ];
            $cursor = $cursor->modify('+1 day');
        }

        return $pairs;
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

        if (! $date instanceof DateTimeImmutable || $date->format(self::DATE_OUTPUT_FORMAT) !== $text) {
            return false;
        }

        return $date->format(self::DATE_OUTPUT_FORMAT);
    }

    /**
     * Mengurai jam secara ketat agar nilai seperti `25:00` ditolak.
     *
     * @param string $value nilai jam dari form
     *
     * @return string|false jam `H:i`, atau false bila tidak valid
     */
    private function parseTime(string $value): string|false
    {
        $time = DateTimeImmutable::createFromFormat(self::TIME_INPUT_FORMAT, $value);

        if (! $time instanceof DateTimeImmutable || $time->format(self::TIME_OUTPUT_FORMAT) !== $value) {
            return false;
        }

        return $time->format(self::TIME_OUTPUT_FORMAT);
    }

    /**
     * Mengubah jam `H:i` atau `H:i:s` menjadi jumlah menit sejak tengah malam.
     *
     * @param string $time jam dalam format `H:i` atau `H:i:s`
     *
     * @return int jumlah menit
     */
    private function timeToMinutes(string $time): int
    {
        $parts = explode(':', $time);

        return (int) $parts[0] * 60 + (int) ($parts[1] ?? 0);
    }

    /**
     * Mengubah nilai input menjadi ID positif.
     *
     * @param mixed $value nilai mentah dari form
     *
     * @return int|null ID positif, atau null bila kosong/tidak sah
     */
    private function positiveInt(mixed $value): ?int
    {
        $text = trim((string) $value);

        if ($text === '' || ! ctype_digit($text)) {
            return null;
        }

        $id = (int) $text;

        return $id > 0 ? $id : null;
    }
}
