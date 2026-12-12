<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Audit\AuditActor;
use App\Domain\Holiday\HolidayDeleteResult;
use App\Domain\Holiday\HolidaySaveResult;
use App\Domain\Holiday\HolidayType;
use App\Repositories\HolidayRepository;
use DateTimeImmutable;

/**
 * Use-case pengelolaan kalender libur dan pemicu hitung ulang.
 *
 * Layer: Service. Controller hanya meneruskan input tervalidasi; aturan
 * keunikan tanggal per lingkup, validasi jenis/departemen, dan penentuan
 * pegawai terdampak berada di sini. Query data dilakukan repository.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-3 dan docs/BUSINESS_RULES.md A5.
 */
final class HolidayService
{
    /** Format penyimpanan kolom DATETIME. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** Format masukan tanggal yang ketat. */
    private const DATE_INPUT_FORMAT = '!Y-m-d';

    /** Format keluaran tanggal setelah diurai. */
    private const DATE_OUTPUT_FORMAT = 'Y-m-d';

    /** Batas panjang kolom `holidays.name`. */
    private const MAX_NAME_LENGTH = 150;

    /**
     * @param HolidayRepository  $repository  akses data hari libur dan pegawai
     * @param CalculationService $calculation pengantre hitung ulang kehadiran
     * @param AuditService       $audit       pencatat jejak audit perubahan
     */
    public function __construct(
        private readonly HolidayRepository $repository,
        private readonly CalculationService $calculation,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * Mengambil satu halaman hari libur beserta filter yang relevan.
     *
     * Nomor halaman dirapikan agar `?page=999` tidak menampilkan halaman kosong.
     *
     * @param string   $search  kata kunci nama, atau string kosong
     * @param string   $type    jenis libur, atau string kosong untuk semua
     * @param string   $scope   `global`, ID departemen, atau string kosong
     * @param int|null $year    tahun kalender, atau null untuk semua tahun
     * @param int      $page    nomor halaman mulai 1
     * @param int      $perPage jumlah baris per halaman
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function list(
        string $search,
        string $type,
        string $scope,
        ?int $year,
        int $page,
        int $perPage,
    ): array {
        $perPage   = max(1, $perPage);
        $total     = $this->repository->countAll($search, $type, $scope, $year);
        $pageCount = max(1, (int) ceil($total / $perPage));
        $page      = min(max(1, $page), $pageCount);

        return [
            'items' => $this->repository->findPage(
                $search,
                $type,
                $scope,
                $year,
                $perPage,
                ($page - 1) * $perPage,
            ),
            'total'   => $total,
            'page'    => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Mengambil departemen untuk filter dan pilihan lingkup pada form.
     *
     * @return list<array<string, mixed>> baris `id`, `code`, `name`
     */
    public function formOptions(): array
    {
        return $this->repository->findDepartmentOptions();
    }

    /**
     * Mencari satu hari libur untuk halaman ubah.
     *
     * @param int $id ID hari libur
     *
     * @return array<string, mixed>|null baris hari libur, atau null bila tidak ada
     */
    public function find(int $id): ?array
    {
        return $this->repository->findById($id);
    }

    /**
     * Membuat hari libur baru lalu mengantrekan hitung ulang pegawai terdampak.
     *
     * Aturan bisnis: FR-MD-3 (tidak ada duplikat tanggal + lingkup) dan
     * BUSINESS_RULES A5 (perubahan libur memicu hitung ulang).
     *
     * @param array<string, mixed> $input data form: holiday_date, name, type, department_id
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return HolidaySaveResult hasil penyimpanan
     *
     * Contoh: libur nasional 2026-12-25 untuk semua departemen => Saved dan
     * seluruh pegawai aktif pada tanggal itu masuk antrian.
     */
    public function create(
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): HolidaySaveResult {
        $outcome = $this->persist(null, $input, $now, $actor ?? AuditActor::system());

        if ($outcome['result'] === HolidaySaveResult::Saved && $outcome['date'] !== null) {
            $this->enqueueAffected($outcome['date'], $outcome['departmentId'], $now);
        }

        return $outcome['result'];
    }

    /**
     * Mengubah hari libur lalu mengantrekan tanggal lama dan tanggal baru.
     *
     * Tanggal lama tetap dihitung ulang agar perubahan tanggal/lingkup tidak
     * meninggalkan status kehadiran yang sudah tidak sesuai.
     *
     * @param int                  $id    ID hari libur
     * @param array<string, mixed> $input data form
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return HolidaySaveResult hasil perubahan
     */
    public function update(
        int $id,
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): HolidaySaveResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return HolidaySaveResult::NotFound;
        }

        $outcome = $this->persist(
            $id,
            $input,
            $now,
            $actor ?? AuditActor::system(),
            $existing,
        );

        if ($outcome['result'] !== HolidaySaveResult::Saved || $outcome['date'] === null) {
            return $outcome['result'];
        }

        $this->enqueueAffected($outcome['date'], $outcome['departmentId'], $now);
        $this->enqueueAffected(
            (string) $existing['holiday_date'],
            $this->nullableId($existing['department_id'] ?? null),
            $now,
        );

        return HolidaySaveResult::Saved;
    }

    /**
     * Menghapus hari libur lalu mengantrekan hitung ulang tanggal tersebut.
     *
     * @param int               $id    ID hari libur
     * @param DateTimeImmutable $now   waktu penghapusan
     * @param AuditActor|null   $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return HolidayDeleteResult hasil penghapusan
     */
    public function delete(
        int $id,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): HolidayDeleteResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return HolidayDeleteResult::NotFound;
        }

        $this->repository->delete($id);
        $this->audit->deleted(
            'holidays',
            $id,
            array_intersect_key(
                $existing,
                array_flip(['holiday_date', 'name', 'type', 'department_id']),
            ),
            $actor ?? AuditActor::system(),
            $now,
        );
        $this->enqueueAffected(
            (string) $existing['holiday_date'],
            $this->nullableId($existing['department_id'] ?? null),
            $now,
        );

        return HolidayDeleteResult::Deleted;
    }

    /**
     * Memvalidasi input lalu menyimpan hari libur baru atau perubahan.
     *
     * @param int|null             $id       ID yang diubah, atau null untuk membuat baru
     * @param array<string, mixed> $input    data form
     * @param DateTimeImmutable    $now      waktu penyimpanan
     * @param AuditActor           $actor    pelaku perubahan
     * @param array<string, mixed>|null $existing baris lama saat mengubah
     *
     * @return array{result: HolidaySaveResult, date: string|null, departmentId: int|null}
     */
    private function persist(
        ?int $id,
        array $input,
        DateTimeImmutable $now,
        AuditActor $actor,
        ?array $existing = null,
    ): array {
        $date         = $this->parseDate($input['holiday_date'] ?? null);
        $name         = trim((string) ($input['name'] ?? ''));
        $type         = HolidayType::tryFrom(trim((string) ($input['type'] ?? '')));
        $departmentId = $this->nullableId($input['department_id'] ?? null);

        if ($date === false) {
            return $this->failure(HolidaySaveResult::InvalidDate);
        }

        if ($type === null) {
            return $this->failure(HolidaySaveResult::InvalidType);
        }

        $failure = $this->validate($date, $name, $departmentId, $id);

        if ($failure !== null) {
            return $this->failure($failure);
        }

        $data = [
            'holiday_date'  => $date,
            'name'          => $name,
            'type'          => $type->value,
            'department_id' => $departmentId,
        ];

        if ($id === null) {
            $newId = $this->repository->insert(
                $data + ['created_at' => $now->format(self::DATETIME_FORMAT)],
            );
            $this->audit->created('holidays', $newId, $data, $actor, $now);
        } else {
            $this->repository->update($id, $data + ['updated_at' => $now->format(self::DATETIME_FORMAT)]);
            $this->audit->updated('holidays', $id, $existing ?? [], $data, $actor, $now);
        }

        return [
            'result'       => HolidaySaveResult::Saved,
            'date'         => $date,
            'departmentId' => $departmentId,
        ];
    }

    /**
     * Menyusun hasil gagal tanpa tanggal/lingkup yang perlu diantrikan.
     *
     * @param HolidaySaveResult $result alasan kegagalan
     *
     * @return array{result: HolidaySaveResult, date: null, departmentId: null}
     */
    private function failure(HolidaySaveResult $result): array
    {
        return ['result' => $result, 'date' => null, 'departmentId' => null];
    }

    /**
     * Memeriksa aturan nama, departemen, dan keunikan tanggal per lingkup.
     *
     * @param string   $date         tanggal valid format `Y-m-d`
     * @param string   $name         nama hari libur
     * @param int|null $departmentId ID departemen, atau null untuk semua
     * @param int|null $id           ID yang diubah, atau null
     *
     * @return HolidaySaveResult|null kegagalan pertama, atau null bila valid
     */
    private function validate(
        string $date,
        string $name,
        ?int $departmentId,
        ?int $id,
    ): ?HolidaySaveResult {
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return HolidaySaveResult::InvalidData;
        }

        if ($departmentId !== null && ! $this->repository->departmentExists($departmentId)) {
            return HolidaySaveResult::InvalidDepartment;
        }

        if ($this->repository->scopeExists($date, $departmentId, $id)) {
            return HolidaySaveResult::DuplicateScope;
        }

        return null;
    }

    /**
     * Mengantrekan seluruh pegawai aktif yang terdampak pada tanggal libur.
     *
     * @param string            $date         tanggal libur format `Y-m-d`
     * @param int|null          $departmentId ID departemen, atau null untuk semua
     * @param DateTimeImmutable $now          waktu penambahan antrian
     */
    private function enqueueAffected(string $date, ?int $departmentId, DateTimeImmutable $now): void
    {
        $pairs = array_map(
            static fn (int $employeeId): array => [
                'employee_id' => $employeeId,
                'work_date'   => $date,
            ],
            $this->repository->findAffectedEmployeeIds($date, $departmentId),
        );

        $this->calculation->enqueueMany($pairs, CalculationService::REASON_HOLIDAY, $now);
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
     * Mengubah nilai departemen opsional menjadi ID positif atau null.
     *
     * @param mixed $value nilai mentah dari form/database
     *
     * @return int|null ID positif, atau null bila kosong/tidak valid
     */
    private function nullableId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
    }
}
