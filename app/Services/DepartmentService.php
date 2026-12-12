<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Audit\AuditActor;
use App\Domain\Department\DepartmentDeleteResult;
use App\Domain\Department\DepartmentHierarchy;
use App\Domain\Department\DepartmentSaveResult;
use App\Repositories\DepartmentRepository;
use DateTimeImmutable;

/**
 * Use-case pengelolaan departemen beserta hierarkinya.
 *
 * Layer: Service. Controller hanya meneruskan input tervalidasi; aturan kode
 * unik, induk melingkar, dan syarat hapus berada di sini. Query data dilakukan
 * repository.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-1.
 */
final class DepartmentService
{
    /** Format penyimpanan kolom DATETIME. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param DepartmentRepository $repository akses data departemen dan pegawai
     * @param AuditService         $audit      pencatat jejak audit perubahan
     */
    public function __construct(
        private readonly DepartmentRepository $repository,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * Mengambil satu halaman departemen beserta ringkasan relasinya.
     *
     * Nomor halaman dirapikan agar `?page=999` tidak menampilkan halaman kosong.
     *
     * @param string $search  kata kunci kode/nama, atau string kosong
     * @param int    $page    nomor halaman mulai 1
     * @param int    $perPage jumlah baris per halaman
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function list(string $search, int $page, int $perPage): array
    {
        $perPage   = max(1, $perPage);
        $total     = $this->repository->countAll($search);
        $pageCount = max(1, (int) ceil($total / $perPage));
        $page      = min(max(1, $page), $pageCount);

        return [
            'items'   => $this->repository->findPage($search, $perPage, ($page - 1) * $perPage),
            'total'   => $total,
            'page'    => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Mengambil pilihan induk dan kepala departemen untuk form.
     *
     * @return array{parents: list<array<string, mixed>>, employees: list<array<string, mixed>>}
     */
    public function formOptions(): array
    {
        return [
            'parents'   => $this->repository->findAll(),
            'employees' => $this->repository->findEmployeeOptions(),
        ];
    }

    /**
     * Mencari satu departemen untuk halaman ubah.
     *
     * @param int $id ID departemen
     *
     * @return array<string, mixed>|null baris departemen, atau null bila tidak ada
     */
    public function find(int $id): ?array
    {
        return $this->repository->findById($id);
    }

    /**
     * Membuat departemen baru.
     *
     * Aturan bisnis: FR-MD-1 (kode unik dan hierarki sah).
     *
     * @param array<string, mixed> $input data form: code, name, parent_id, head_employee_id
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return DepartmentSaveResult hasil penyimpanan
     *
     * Contoh: kode `HRD` dengan induk kosong => Saved dan baris baru dibuat.
     */
    public function create(
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): DepartmentSaveResult {
        return $this->persist(null, $input, $now, $actor ?? AuditActor::system());
    }

    /**
     * Mengubah departemen yang sudah ada.
     *
     * Aturan bisnis: FR-MD-1 (induk tidak boleh melingkar).
     *
     * @param int                  $id    ID departemen
     * @param array<string, mixed> $input data form: code, name, parent_id, head_employee_id
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return DepartmentSaveResult hasil perubahan
     */
    public function update(
        int $id,
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): DepartmentSaveResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return DepartmentSaveResult::NotFound;
        }

        return $this->persist($id, $input, $now, $actor ?? AuditActor::system(), $existing);
    }

    /**
     * Menghapus departemen bila tidak dipakai data lain.
     *
     * Aturan bisnis: FR-MD-1 (tidak boleh dihapus bila masih punya pegawai
     * atau sub-departemen); akun pengguna dan kalender libur juga menahan
     * penghapusan agar foreign key database tidak dilanggar.
     *
     * @param int               $id    ID departemen
     * @param DateTimeImmutable $now   waktu penghapusan
     * @param AuditActor|null   $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return DepartmentDeleteResult hasil penghapusan
     */
    public function delete(
        int $id,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): DepartmentDeleteResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return DepartmentDeleteResult::NotFound;
        }

        if ($this->repository->hasChildren($id)) {
            return DepartmentDeleteResult::HasChildren;
        }

        if ($this->repository->hasEmployees($id)) {
            return DepartmentDeleteResult::HasEmployees;
        }

        if ($this->repository->hasUsers($id)) {
            return DepartmentDeleteResult::HasUsers;
        }

        if ($this->repository->hasHolidays($id)) {
            return DepartmentDeleteResult::HasHolidays;
        }

        $this->repository->delete($id);
        $this->audit->deleted(
            'departments',
            $id,
            array_intersect_key(
                $existing,
                array_flip(['code', 'name', 'parent_id', 'head_employee_id']),
            ),
            $actor ?? AuditActor::system(),
            $now,
        );

        return DepartmentDeleteResult::Deleted;
    }

    /**
     * Memvalidasi relasi lalu menyimpan departemen baru atau perubahan.
     *
     * @param int|null             $id       ID departemen yang diubah, atau null untuk membuat baru
     * @param array<string, mixed> $input    data form
     * @param DateTimeImmutable    $now      waktu penyimpanan
     * @param AuditActor           $actor    pelaku perubahan
     * @param array<string, mixed>|null $existing baris lama saat mengubah
     *
     * @return DepartmentSaveResult hasil validasi dan penyimpanan
     */
    private function persist(
        ?int $id,
        array $input,
        DateTimeImmutable $now,
        AuditActor $actor,
        ?array $existing = null,
    ): DepartmentSaveResult {
        $code         = trim((string) ($input['code'] ?? ''));
        $name         = trim((string) ($input['name'] ?? ''));
        $parentId     = $this->nullableId($input['parent_id'] ?? null);
        $headEmployee = $this->nullableId($input['head_employee_id'] ?? null);

        if ($this->repository->codeExists($code, $id)) {
            return DepartmentSaveResult::DuplicateCode;
        }

        if ($parentId !== null && $this->repository->findById($parentId) === null) {
            return DepartmentSaveResult::InvalidParent;
        }

        if ($id !== null && $parentId !== null && $this->createsCycle($id, $parentId)) {
            return DepartmentSaveResult::ParentCycle;
        }

        if ($headEmployee !== null && ! $this->repository->employeeExists($headEmployee)) {
            return DepartmentSaveResult::InvalidHeadEmployee;
        }

        $data = [
            'parent_id'        => $parentId,
            'code'             => $code,
            'name'             => $name,
            'head_employee_id' => $headEmployee,
        ];

        if ($id === null) {
            $newId = $this->repository->insert(
                $data + ['created_at' => $now->format(self::DATETIME_FORMAT)],
            );
            $this->audit->created('departments', $newId, $data, $actor, $now);

            return DepartmentSaveResult::Saved;
        }

        $this->repository->update($id, $data + ['updated_at' => $now->format(self::DATETIME_FORMAT)]);
        $this->audit->updated('departments', $id, $existing ?? [], $data, $actor, $now);

        return DepartmentSaveResult::Saved;
    }

    /**
     * Memeriksa apakah calon induk membuat hierarki melingkar.
     *
     * @param int $departmentId ID departemen yang diubah
     * @param int $parentId     ID calon induk
     *
     * @return bool true bila induk harus ditolak
     */
    private function createsCycle(int $departmentId, int $parentId): bool
    {
        $hierarchy = DepartmentHierarchy::fromRows($this->repository->findAll());

        return $hierarchy->wouldCreateCycle($departmentId, $parentId);
    }

    /**
     * Mengubah nilai form opsional menjadi ID positif atau null.
     *
     * @param mixed $value nilai mentah dari form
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
