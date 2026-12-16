<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Audit\AuditActor;
use App\Domain\Employee\EmployeeImportResult;
use App\Domain\Employee\EmployeeSaveResult;
use App\Domain\Employee\EmployeeStatusResult;
use App\Repositories\EmployeeRepository;
use DateTimeImmutable;

/**
 * Use-case pengelolaan pegawai, status aktif, dan impor CSV.
 *
 * Layer: Service. Controller hanya meneruskan input tervalidasi; aturan
 * keunikan nomor pegawai/PIN, validasi departemen, normalisasi nilai opsional,
 * dan pemrosesan baris CSV berada di sini. Query data dilakukan repository.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-2 dan docs/BUSINESS_RULES.md §5.
 */
final class EmployeeService
{
    /** Format penyimpanan kolom DATETIME. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** Format masukan tanggal yang ketat. */
    private const DATE_INPUT_FORMAT = '!Y-m-d';

    /** Format keluaran tanggal setelah diurai. */
    private const DATE_OUTPUT_FORMAT = 'Y-m-d';

    /** Batas panjang kolom `employees.employee_no`. */
    private const MAX_EMPLOYEE_NO_LENGTH = 30;

    /** Batas panjang kolom `employees.pin`. */
    private const MAX_PIN_LENGTH = 20;

    /** Batas panjang kolom `employees.nik`. */
    private const MAX_NIK_LENGTH = 20;

    /** Batas panjang kolom `employees.name`. */
    private const MAX_NAME_LENGTH = 150;

    /** Batas panjang kolom `employees.device_name`. */
    private const MAX_DEVICE_NAME_LENGTH = 150;

    /** Batas panjang kolom `employees.position`. */
    private const MAX_POSITION_LENGTH = 100;

    /** Batas panjang kolom `departments.code`. */
    private const MAX_DEPARTMENT_CODE_LENGTH = 20;

    /** Pola PIN sesuai protokol ADMS. */
    private const PIN_PATTERN = '/^[A-Za-z0-9_-]{1,20}$/';

    /** Kolom CSV yang dikenali, sesuai docs/TASKS.md T-010. */
    private const CSV_COLUMNS = [
        'employee_no',
        'pin',
        'nik',
        'name',
        'department_code',
        'position',
        'join_date',
    ];

    /** Posisi kolom ketika CSV tidak memakai baris header. */
    private const CSV_FIXED_POSITIONS = [
        'employee_no'     => 0,
        'pin'             => 1,
        'nik'             => 2,
        'name'            => 3,
        'department_code' => 4,
        'position'        => 5,
        'join_date'       => 6,
    ];

    /**
     * @param EmployeeRepository      $repository akses data pegawai dan departemen
     * @param AuditService            $audit      pencatat jejak audit perubahan
     * @param EmployeeNameSyncService $nameSync   sinkronisasi nama ke mesin
     */
    public function __construct(
        private readonly EmployeeRepository $repository,
        private readonly AuditService $audit,
        private readonly EmployeeNameSyncService $nameSync,
    ) {
    }

    /**
     * Mengambil satu halaman pegawai beserta filter pencarian dan status.
     *
     * Nomor halaman dirapikan agar `?page=999` tidak menampilkan halaman kosong.
     *
     * @param string $search       kata kunci nomor pegawai, PIN, NIK, atau nama
     * @param string $status       `active`, `inactive`, atau string kosong
     * @param int    $departmentId ID departemen, atau 0 untuk semua
     * @param int    $page         nomor halaman mulai 1
     * @param int    $perPage      jumlah baris per halaman
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function list(
        string $search,
        string $status,
        int $departmentId,
        int $page,
        int $perPage,
    ): array {
        $perPage   = max(1, $perPage);
        $total     = $this->repository->countAll($search, $status, $departmentId);
        $pageCount = max(1, (int) ceil($total / $perPage));
        $page      = min(max(1, $page), $pageCount);

        return [
            'items' => $this->repository->findPage(
                $search,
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
     * Mengambil departemen untuk pilihan pada form pegawai.
     *
     * @return list<array<string, mixed>> baris `id`, `code`, `name`
     */
    public function formOptions(): array
    {
        return $this->repository->findDepartmentOptions();
    }

    /**
     * Mencari satu pegawai untuk halaman ubah.
     *
     * @param int $id ID pegawai
     *
     * @return array<string, mixed>|null baris pegawai, atau null bila tidak ada
     */
    public function find(int $id): ?array
    {
        return $this->repository->findById($id);
    }

    /**
     * Membuat pegawai baru dengan status aktif.
     *
     * Aturan bisnis: FR-MD-2 (nomor pegawai dan PIN unik).
     *
     * @param array<string, mixed> $input data form pegawai
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return EmployeeSaveResult hasil penyimpanan
     *
     * Contoh: nomor `E001` dan PIN `1001` yang belum dipakai => Saved.
     */
    public function create(
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): EmployeeSaveResult {
        return $this->persist(null, $input, $now, $actor ?? AuditActor::system());
    }

    /**
     * Mengubah pegawai yang sudah ada tanpa mengubah status aktifnya.
     *
     * Bila nama efektif yang dipakai mesin berubah, sinkronisasi otomatis
     * dijalankan setelah data tersimpan. Nama efektif mengutamakan
     * `device_name` bila field tersebut diisi.
     *
     * @param int                  $id    ID pegawai
     * @param array<string, mixed> $input data form pegawai
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return EmployeeSaveResult hasil perubahan
     */
    public function update(
        int $id,
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): EmployeeSaveResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return EmployeeSaveResult::NotFound;
        }

        $oldName = $this->effectiveName((string) ($existing['device_name'] ?? ''), (string) $existing['name']);
        $result  = $this->persist($id, $input, $now, $actor ?? AuditActor::system(), $existing);

        if ($result !== EmployeeSaveResult::Saved) {
            return $result;
        }

        $newName = $this->effectiveName((string) ($input['device_name'] ?? ''), (string) ($input['name'] ?? ''));

        $this->nameSync->syncOnNameChange(
            $id,
            $oldName,
            $newName,
            trim((string) ($input['pin'] ?? (string) $existing['pin'])),
            $now,
        );

        return $result;
    }

    /**
     * Menonaktifkan atau mengaktifkan pegawai tanpa menghapus barisnya.
     *
     * Aturan bisnis: FR-MD-2 (pegawai dinonaktifkan, bukan dihapus).
     *
     * @param int               $id       ID pegawai
     * @param bool              $isActive true untuk mengaktifkan, false untuk menonaktifkan
     * @param DateTimeImmutable $now      waktu perubahan
     * @param AuditActor|null   $actor    pelaku perubahan, atau null untuk proses sistem
     *
     * @return EmployeeStatusResult hasil perubahan status
     */
    public function setStatus(
        int $id,
        bool $isActive,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): EmployeeStatusResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return EmployeeStatusResult::NotFound;
        }

        $status = $isActive ? 'active' : 'inactive';
        $this->repository->setStatus($id, $status, $now->format(self::DATETIME_FORMAT));
        $this->audit->updated(
            'employees',
            $id,
            ['status' => $existing['status'] ?? null],
            ['status' => $status],
            $actor ?? AuditActor::system(),
            $now,
        );

        return EmployeeStatusResult::Updated;
    }

    /**
     * Mengimpor pegawai dari isi berkas CSV.
     *
     * Baris yang gagal divalidasi dilewati, sedangkan baris valid tetap
     * disimpan. Header kolom opsional; bila ada, urutan kolom mengikuti nama
     * header. Tanpa header, urutan kolom mengikuti docs/TASKS.md T-010.
     *
     * @param string            $content isi berkas CSV (UTF-8)
     * @param DateTimeImmutable $now     waktu penyimpanan
     * @param AuditActor|null   $actor   pelaku perubahan, atau null untuk proses sistem
     *
     * @return EmployeeImportResult ringkasan jumlah berhasil dan rincian error
     *
     * Contoh: baris `E001` valid dan baris `E002` memakai departemen tak
     * dikenal => imported 1, skipped 1, errors berisi nomor baris `E002`.
     */
    public function import(
        string $content,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): EmployeeImportResult {
        $parsed   = $this->parseCsv($content);
        $errors   = $parsed['errors'];
        $imported = 0;

        foreach ($parsed['rows'] as $row) {
            $fields = $row['fields'];
            $error  = $this->validateImportRow($fields);

            if ($error !== null) {
                $errors[] = $this->importError($row['line'], $fields, $error);

                continue;
            }

            $departmentId = $this->repository->findDepartmentIdByCode($fields['department_code']);

            if ($departmentId === null) {
                $errors[] = $this->importError(
                    $row['line'],
                    $fields,
                    'Kode departemen tidak ditemukan.',
                );

                continue;
            }

            $result = $this->create($this->importPayload($fields, $departmentId), $now, $actor);

            if ($result !== EmployeeSaveResult::Saved) {
                $errors[] = $this->importError(
                    $row['line'],
                    $fields,
                    $this->saveErrorMessage($result),
                );

                continue;
            }

            $imported++;
        }

        return new EmployeeImportResult($imported, count($errors), $errors);
    }

    /**
     * Memvalidasi relasi lalu menyimpan pegawai baru atau perubahan.
     *
     * @param int|null             $id       ID pegawai yang diubah, atau null untuk membuat baru
     * @param array<string, mixed> $input    data form
     * @param DateTimeImmutable    $now      waktu penyimpanan
     * @param AuditActor           $actor    pelaku perubahan
     * @param array<string, mixed>|null $existing baris lama saat mengubah
     *
     * @return EmployeeSaveResult hasil validasi dan penyimpanan
     */
    private function persist(
        ?int $id,
        array $input,
        DateTimeImmutable $now,
        AuditActor $actor,
        ?array $existing = null,
    ): EmployeeSaveResult {
        $employeeNo   = trim((string) ($input['employee_no'] ?? ''));
        $pin          = trim((string) ($input['pin'] ?? ''));
        $nik          = $this->nullableString($input['nik'] ?? null);
        $name         = trim((string) ($input['name'] ?? ''));
        $deviceName   = $this->nullableString($input['device_name'] ?? null);
        $departmentId = (int) ($input['department_id'] ?? 0);
        $position     = $this->nullableString($input['position'] ?? null);
        $joinDate     = $this->parseOptionalDate($input['join_date'] ?? null);
        $resignDate   = $this->parseOptionalDate($input['resign_date'] ?? null);

        if (! $this->isInputShapeValid($employeeNo, $pin, $nik, $name, $deviceName, $position, $departmentId)) {
            return EmployeeSaveResult::InvalidData;
        }

        if ($joinDate === false || $resignDate === false) {
            return EmployeeSaveResult::InvalidDate;
        }

        if ($this->repository->employeeNoExists($employeeNo, $id)) {
            return EmployeeSaveResult::DuplicateEmployeeNo;
        }

        if ($this->repository->pinExists($pin, $id)) {
            return EmployeeSaveResult::DuplicatePin;
        }

        if (! $this->repository->departmentExists($departmentId)) {
            return EmployeeSaveResult::InvalidDepartment;
        }

        $data = [
            'employee_no'   => $employeeNo,
            'pin'           => $pin,
            'nik'           => $nik,
            'name'          => $name,
            'device_name'   => $deviceName,
            'department_id' => $departmentId,
            'position'      => $position,
            'join_date'     => $joinDate,
            'resign_date'   => $resignDate,
        ];

        if ($id === null) {
            $newId = $this->repository->insert($data + [
                'status'     => 'active',
                'created_at' => $now->format(self::DATETIME_FORMAT),
            ]);
            $this->audit->created(
                'employees',
                $newId,
                $data + ['status' => 'active'],
                $actor,
                $now,
            );

            return EmployeeSaveResult::Saved;
        }

        $this->repository->update($id, $data + [
            'updated_at' => $now->format(self::DATETIME_FORMAT),
        ]);
        $this->audit->updated('employees', $id, $existing ?? [], $data, $actor, $now);

        return EmployeeSaveResult::Saved;
    }

    /**
     * Memeriksa panjang dan pola field wajib pegawai.
     *
     * @param string      $employeeNo   nomor pegawai
     * @param string      $pin          PIN mesin
     * @param string|null $nik          NIK opsional
     * @param string      $name         nama pegawai
     * @param string|null $deviceName   nama alternatif untuk mesin
     * @param string|null $position     jabatan opsional
     * @param int         $departmentId ID departemen
     *
     * @return bool true bila seluruh field memenuhi batas kolom
     */
    private function isInputShapeValid(
        string $employeeNo,
        string $pin,
        ?string $nik,
        string $name,
        ?string $deviceName,
        ?string $position,
        int $departmentId,
    ): bool {
        return $employeeNo !== ''
            && $pin !== ''
            && $name !== ''
            && $departmentId > 0
            && mb_strlen($employeeNo) <= self::MAX_EMPLOYEE_NO_LENGTH
            && mb_strlen($pin) <= self::MAX_PIN_LENGTH
            && mb_strlen($name) <= self::MAX_NAME_LENGTH
            && ($deviceName === null || mb_strlen($deviceName) <= self::MAX_DEVICE_NAME_LENGTH)
            && ($nik === null || mb_strlen($nik) <= self::MAX_NIK_LENGTH)
            && ($position === null || mb_strlen($position) <= self::MAX_POSITION_LENGTH)
            && preg_match(self::PIN_PATTERN, $pin) === 1;
    }

    /**
     * Memvalidasi satu baris CSV sebelum disimpan.
     *
     * @param array<string, string> $fields nilai kolom yang sudah dipetakan
     *
     * @return string|null pesan kesalahan pertama, atau null bila valid
     */
    private function validateImportRow(array $fields): ?string
    {
        $employeeNo = $fields['employee_no'];
        $pin        = $fields['pin'];
        $name       = $fields['name'];
        $department = $fields['department_code'];

        if ($employeeNo === '') {
            return 'Nomor pegawai wajib diisi.';
        }

        if (mb_strlen($employeeNo) > self::MAX_EMPLOYEE_NO_LENGTH) {
            return 'Nomor pegawai maksimal ' . self::MAX_EMPLOYEE_NO_LENGTH . ' karakter.';
        }

        if ($pin === '') {
            return 'PIN wajib diisi.';
        }

        if (preg_match(self::PIN_PATTERN, $pin) !== 1) {
            return 'PIN hanya boleh huruf, angka, garis bawah, atau tanda hubung (maksimal 20 karakter).';
        }

        if ($name === '') {
            return 'Nama wajib diisi.';
        }

        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return 'Nama maksimal ' . self::MAX_NAME_LENGTH . ' karakter.';
        }

        if ($department === '') {
            return 'Kode departemen wajib diisi.';
        }

        if (mb_strlen($department) > self::MAX_DEPARTMENT_CODE_LENGTH) {
            return 'Kode departemen maksimal ' . self::MAX_DEPARTMENT_CODE_LENGTH . ' karakter.';
        }

        if (mb_strlen($fields['nik']) > self::MAX_NIK_LENGTH) {
            return 'NIK maksimal ' . self::MAX_NIK_LENGTH . ' karakter.';
        }

        if (mb_strlen($fields['position']) > self::MAX_POSITION_LENGTH) {
            return 'Jabatan maksimal ' . self::MAX_POSITION_LENGTH . ' karakter.';
        }

        if ($fields['join_date'] !== '' && $this->parseOptionalDate($fields['join_date']) === false) {
            return 'Tanggal masuk harus berformat YYYY-MM-DD dan valid.';
        }

        return null;
    }

    /**
     * Menyusun payload service dari satu baris CSV yang valid.
     *
     * @param array<string, string> $fields       kolom CSV
     * @param int                   $departmentId ID departemen hasil pemetaan kode
     *
     * @return array<string, mixed> payload untuk `create()`
     */
    private function importPayload(array $fields, int $departmentId): array
    {
        return [
            'employee_no'   => $fields['employee_no'],
            'pin'           => $fields['pin'],
            'nik'           => $fields['nik'],
            'name'          => $fields['name'],
            'department_id' => $departmentId,
            'position'      => $fields['position'],
            'join_date'     => $fields['join_date'],
        ];
    }

    /**
     * Membuat satu entri error impor dengan identitas baris yang mudah dicari.
     *
     * @param int                   $line    nomor baris pada berkas
     * @param array<string, string> $fields  kolom CSV
     * @param string                $message pesan kesalahan
     *
     * @return array{line: int, identifier: string, message: string} entri error
     */
    private function importError(int $line, array $fields, string $message): array
    {
        $identifier = $fields['employee_no'] !== ''
            ? $fields['employee_no']
            : ($fields['pin'] !== '' ? $fields['pin'] : '-');

        return [
            'line'       => $line,
            'identifier' => $identifier,
            'message'    => $message,
        ];
    }

    /**
     * Menerjemahkan hasil penyimpanan menjadi pesan untuk laporan impor.
     *
     * @param EmployeeSaveResult $result hasil penyimpanan selain Saved/NotFound
     *
     * @return string pesan kesalahan
     */
    private function saveErrorMessage(EmployeeSaveResult $result): string
    {
        return match ($result) {
            EmployeeSaveResult::DuplicateEmployeeNo => 'Nomor pegawai sudah digunakan.',
            EmployeeSaveResult::DuplicatePin        => 'PIN sudah digunakan.',
            EmployeeSaveResult::InvalidDepartment   => 'Departemen tidak ditemukan.',
            EmployeeSaveResult::InvalidDate         => 'Tanggal harus berformat YYYY-MM-DD dan valid.',
            EmployeeSaveResult::InvalidData         => 'Data pegawai tidak valid.',
            default                                 => 'Pegawai gagal disimpan.',
        };
    }

    /**
     * Mengurai isi CSV menjadi baris data yang sudah dipetakan per kolom.
     *
     * Pemisah koma atau titik koma dideteksi dari baris pertama. Baris header
     * dikenali bila memuat `employee_no` dan `pin`. Baris kosong dilewati.
     *
     * @param string $content isi berkas CSV
     *
     * @return array{
     *     rows: list<array{line: int, fields: array<string, string>}>,
     *     errors: list<array{line: int, identifier: string, message: string}>
     * }
     */
    private function parseCsv(string $content): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $this->stripBom($content));

        if ($lines === false) {
            $lines = [];
        }

        $delimiter  = $this->detectDelimiter($lines);
        $columnMap  = null;
        $isFirstRow = true;
        $rows       = [];

        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }

            $fields = $this->splitLine($line, $delimiter);

            if ($isFirstRow) {
                $isFirstRow = false;

                if ($this->looksLikeHeader($fields)) {
                    $columnMap = $this->buildColumnMap($fields);

                    continue;
                }
            }

            $rows[] = [
                'line'   => $index + 1,
                'fields' => $this->mapFields($fields, $columnMap),
            ];
        }

        if ($rows === []) {
            return [
                'rows'   => [],
                'errors' => [[
                    'line'       => 1,
                    'identifier' => '-',
                    'message'    => 'Berkas CSV tidak berisi baris data.',
                ]],
            ];
        }

        return ['rows' => $rows, 'errors' => []];
    }

    /**
     * Menghapus penanda BOM UTF-8 di awal berkas.
     *
     * @param string $content isi berkas
     *
     * @return string isi tanpa BOM
     */
    private function stripBom(string $content): string
    {
        return str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
    }

    /**
     * Memilih pemisah kolom berdasarkan baris pertama yang tidak kosong.
     *
     * @param list<string> $lines baris berkas
     *
     * @return string `;` atau `,`
     */
    private function detectDelimiter(array $lines): string
    {
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            return substr_count($line, ';') > substr_count($line, ',') ? ';' : ',';
        }

        return ',';
    }

    /**
     * Memecah satu baris CSV menjadi kolom yang sudah dipangkas.
     *
     * @param string $line      baris CSV
     * @param string $delimiter pemisah kolom
     *
     * @return list<string> nilai kolom
     */
    private function splitLine(string $line, string $delimiter): array
    {
        $fields = str_getcsv($line, $delimiter, '"', '');

        return array_map(
            static fn (mixed $value): string => trim((string) $value),
            $fields,
        );
    }

    /**
     * Menentukan apakah baris pertama adalah header kolom.
     *
     * @param list<string> $fields nilai kolom baris pertama
     *
     * @return bool true bila baris memuat nama kolom wajib
     */
    private function looksLikeHeader(array $fields): bool
    {
        $normalized = array_map(
            static fn (string $value): string => strtolower($value),
            $fields,
        );

        return in_array('employee_no', $normalized, true)
            && in_array('pin', $normalized, true);
    }

    /**
     * Memetakan nama kolom header ke indeksnya.
     *
     * @param list<string> $fields nilai kolom header
     *
     * @return array<string, int|null> indeks tiap kolom, atau null bila tidak ada
     */
    private function buildColumnMap(array $fields): array
    {
        $normalized = array_map(
            static fn (string $value): string => strtolower($value),
            $fields,
        );
        $map        = [];

        foreach (self::CSV_COLUMNS as $column) {
            $index       = array_search($column, $normalized, true);
            $map[$column] = $index === false ? null : (int) $index;
        }

        return $map;
    }

    /**
     * Mengambil nilai kolom sesuai header atau posisi tetap.
     *
     * @param list<string>               $fields    nilai kolom satu baris
     * @param array<string, int|null>|null $columnMap peta header, atau null untuk posisi tetap
     *
     * @return array<string, string> nilai per nama kolom CSV
     */
    private function mapFields(array $fields, ?array $columnMap): array
    {
        $mapped = [];

        foreach (self::CSV_COLUMNS as $column) {
            $index = $columnMap === null
                ? self::CSV_FIXED_POSITIONS[$column]
                : $columnMap[$column];

            $mapped[$column] = $index === null ? '' : ($fields[$index] ?? '');
        }

        return $mapped;
    }

    /**
     * Mengurai tanggal opsional secara ketat.
     *
     * @param mixed $value nilai tanggal dari form/CSV
     *
     * @return string|false|null tanggal `Y-m-d`, null bila kosong, atau false bila tidak valid
     */
    private function parseOptionalDate(mixed $value): string|false|null
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat(self::DATE_INPUT_FORMAT, $text);

        if (! $date instanceof DateTimeImmutable || $date->format(self::DATE_OUTPUT_FORMAT) !== $text) {
            return false;
        }

        return $date->format(self::DATE_OUTPUT_FORMAT);
    }

    /**
     * Mengubah nilai opsional menjadi string terpangkas atau null.
     *
     * @param mixed $value nilai mentah
     *
     * @return string|null string tanpa spasi tepi, atau null bila kosong
     */
    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * Menentukan nama yang dipakai mesin dari field nama pegawai.
     *
     * @param string $deviceName nama alternatif untuk mesin, boleh kosong
     * @param string $name       nama lengkap pegawai
     *
     * @return string nama efektif yang disimpan/dikirim ke mesin
     */
    private function effectiveName(string $deviceName, string $name): string
    {
        $trimmedDeviceName = trim($deviceName);

        return $trimmedDeviceName === '' ? trim($name) : $trimmedDeviceName;
    }
}
