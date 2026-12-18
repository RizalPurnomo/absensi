<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Audit\AuditActor;
use App\Domain\Auth\Role;
use App\Domain\Auth\UserSaveResult;
use App\Repositories\DepartmentRepository;
use App\Repositories\UserRepository;
use DateTimeImmutable;

/**
 * Mengelola akun pengguna halaman admin.
 *
 * Layer: Service. Controller hanya meneruskan input tervalidasi; normalisasi,
 * pengecekan relasi, pembuatan hash password, dan pencatatan audit berada di
 * sini. Hash password tidak pernah dikirim ke audit log.
 *
 * Aturan bisnis: docs/PRD.md §2.3 dan docs/UI_REPORTS.md §7.1–§7.2.
 */
final class UserService
{
    /** Panjang minimum password, mengikuti halaman ganti password. */
    public const MIN_PASSWORD_LENGTH = 8;

    /** Nama entitas untuk jejak audit. */
    private const AUDIT_ENTITY = 'users';

    /** Kolom akun yang boleh masuk jejak audit. */
    private const AUDIT_FIELDS = [
        'username',
        'name',
        'role',
        'department_id',
        'is_active',
        'must_change_password',
    ];

    /**
     * @param UserRepository       $users       akses data akun
     * @param DepartmentRepository $departments akses pilihan departemen
     * @param AuditService         $audit       pencatatan jejak perubahan
     */
    public function __construct(
        private readonly UserRepository $users,
        private readonly DepartmentRepository $departments,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * Mengambil satu halaman daftar akun.
     *
     * @param string $search  kata kunci username/nama, atau string kosong
     * @param int    $page    nomor halaman berbasis satu
     * @param int    $perPage jumlah baris per halaman
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int} halaman daftar akun
     */
    public function list(string $search, int $page, int $perPage): array
    {
        $page    = max(1, $page);
        $perPage = max(1, $perPage);
        $offset  = ($page - 1) * $perPage;

        return [
            'items'   => $this->users->list($search, $perPage, $offset),
            'total'   => $this->users->countFiltered($search),
            'page'    => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Mencari satu akun beserta nama departemen.
     *
     * @param int $id ID akun
     *
     * @return array<string, mixed>|null baris akun, atau null bila tidak ada
     */
    public function find(int $id): ?array
    {
        return $this->users->find($id);
    }

    /**
     * Mengambil departemen yang dapat dipilih pada form akun.
     *
     * @return list<array<string, mixed>> baris departemen berisi `id`, `code`, dan `name`
     */
    public function departmentOptions(): array
    {
        return $this->departments->findAll();
    }

    /**
     * Membuat akun baru dengan password awal.
     *
     * Aturan bisnis: akun baru memakai password_hash() dan ditandai wajib
     * mengganti password pada login pertama (asumsi T-036).
     *
     * @param array<string, mixed> $input    data form: username, name, role, department_id
     * @param string               $password password mentah dari form
     * @param DateTimeImmutable    $now      waktu pembuatan
     * @param AuditActor|null      $actor    pelaku perubahan, atau null untuk proses sistem
     *
     * @return UserSaveResult hasil penyimpanan
     *
     * Contoh: input role `hr` tanpa departemen => Saved.
     */
    public function create(
        array $input,
        #[\SensitiveParameter] string $password,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): UserSaveResult {
        return $this->persist(null, $input, $password, $now, $actor ?? AuditActor::system());
    }

    /**
     * Mengubah akun yang sudah ada.
     *
     * Password boleh dikosongkan untuk mempertahankan hash lama. Admin tidak
     * dapat menurunkan perannya sendiri lewat halaman ini (asumsi T-036).
     *
     * @param int                  $id       ID akun
     * @param array<string, mixed> $input    data form: username, name, role, department_id
     * @param string               $password password baru, atau string kosong
     * @param DateTimeImmutable    $now      waktu perubahan
     * @param AuditActor|null      $actor    pelaku perubahan, atau null untuk proses sistem
     *
     * @return UserSaveResult hasil penyimpanan
     */
    public function update(
        int $id,
        array $input,
        #[\SensitiveParameter] string $password,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): UserSaveResult {
        $existing = $this->users->find($id);

        if ($existing === null) {
            return UserSaveResult::NotFound;
        }

        return $this->persist($id, $input, $password, $now, $actor ?? AuditActor::system(), $existing);
    }

    /**
     * Mengaktifkan atau menonaktifkan akun tanpa menghapus baris.
     *
     * Aturan bisnis: UI_REPORTS §7.2 (hapus data master berarti nonaktifkan).
     *
     * @param int               $id       ID akun
     * @param bool              $isActive status baru
     * @param DateTimeImmutable $now      waktu perubahan
     * @param AuditActor|null   $actor    pelaku perubahan, atau null untuk proses sistem
     *
     * @return UserSaveResult hasil perubahan
     */
    public function setActive(
        int $id,
        bool $isActive,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): UserSaveResult {
        $existing = $this->users->find($id);

        if ($existing === null) {
            return UserSaveResult::NotFound;
        }

        $actor ??= AuditActor::system();

        if (! $isActive && $actor->userId === $id) {
            return UserSaveResult::CannotModifySelf;
        }

        $this->users->update($id, ['is_active' => (int) $isActive], $now);
        $this->audit->updated(
            self::AUDIT_ENTITY,
            $id,
            $this->auditValues($existing),
            $this->auditValues(['is_active' => (int) $isActive]),
            $actor,
            $now,
        );

        return UserSaveResult::Saved;
    }

    /**
     * Menyimpan akun baru atau perubahan akun yang sudah divalidasi.
     *
     * @param int|null             $id       ID akun yang diubah, atau null untuk membuat baru
     * @param array<string, mixed> $input    data form
     * @param string               $password password mentah, atau string kosong saat mengubah
     * @param DateTimeImmutable    $now      waktu penyimpanan
     * @param AuditActor           $actor    pelaku perubahan
     * @param array<string, mixed>|null $existing baris lama saat mengubah
     *
     * @return UserSaveResult hasil penyimpanan
     */
    private function persist(
        ?int $id,
        array $input,
        string $password,
        DateTimeImmutable $now,
        AuditActor $actor,
        ?array $existing = null,
    ): UserSaveResult {
        $prepared = $this->prepare($input, $id, $password, $actor->userId, $existing);

        if ($prepared instanceof UserSaveResult) {
            return $prepared;
        }

        if ($id === null) {
            $newId = $this->users->insert($prepared, $now);
            $this->audit->created(self::AUDIT_ENTITY, $newId, $this->auditValues($prepared), $actor, $now);

            return UserSaveResult::Saved;
        }

        $this->users->update($id, $prepared, $now);
        $this->audit->updated(
            self::AUDIT_ENTITY,
            $id,
            $this->auditValues($existing ?? []),
            $this->auditValues($prepared),
            $actor,
            $now,
        );

        return UserSaveResult::Saved;
    }

    /**
     * Menormalisasi dan memeriksa input akun sebelum ditulis.
     *
     * @param array<string, mixed> $input    data form
     * @param int|null             $id       ID akun yang diubah, atau null saat membuat baru
     * @param string               $password password mentah, atau string kosong saat mengubah
     * @param int|null             $actorId  ID admin yang melakukan aksi
     * @param array<string, mixed>|null $existing baris lama saat mengubah
     *
     * @return array<string, mixed>|UserSaveResult kolom siap simpan, atau alasan kegagalan
     */
    private function prepare(
        array $input,
        ?int $id,
        string $password,
        ?int $actorId,
        ?array $existing,
    ): array|UserSaveResult {
        $username     = trim((string) ($input['username'] ?? ''));
        $name         = trim((string) ($input['name'] ?? ''));
        $role         = Role::tryFrom((string) ($input['role'] ?? ''));
        $departmentId = $this->nullableId($input['department_id'] ?? null);

        if ($username === '' || $name === '' || $role === null) {
            return UserSaveResult::InvalidInput;
        }

        if ($this->invalidPassword($password, $id)) {
            return UserSaveResult::InvalidInput;
        }

        if ($actorId !== null && $id === $actorId && $existing !== null
            && (string) ($existing['role'] ?? '') === Role::Admin->value && $role !== Role::Admin) {
            return UserSaveResult::CannotModifySelf;
        }

        if ($this->users->usernameExists($username, $id)) {
            return UserSaveResult::DuplicateUsername;
        }

        if (($departmentId !== null && ! $this->users->departmentExists($departmentId))
            || ($role === Role::Supervisor && $departmentId === null)) {
            return UserSaveResult::InvalidDepartment;
        }

        return $this->accountValues($username, $name, $role, $departmentId, $password, $id);
    }

    /**
     * Merakit kolom akun yang akan disimpan.
     *
     * @param string        $username     username bersih
     * @param string        $name         nama lengkap bersih
     * @param Role          $role         peran akun
     * @param int|null      $departmentId ID departemen atau null
     * @param string        $password     password baru, atau string kosong
     * @param int|null      $id           ID akun yang diubah, atau null saat membuat baru
     *
     * @return array<string, mixed> kolom akun tanpa waktu
     */
    private function accountValues(
        string $username,
        string $name,
        Role $role,
        ?int $departmentId,
        string $password,
        ?int $id,
    ): array {
        $values = [
            'username'      => $username,
            'name'          => $name,
            'role'          => $role->value,
            'department_id' => $departmentId,
        ];

        if ($id === null) {
            return $values + [
                'is_active'            => 1,
                'password_hash'        => password_hash($password, PASSWORD_DEFAULT),
                'must_change_password' => 1,
            ];
        }

        if ($password !== '') {
            return $values + [
                'password_hash'        => password_hash($password, PASSWORD_DEFAULT),
                'must_change_password' => 1,
            ];
        }

        return $values;
    }

    /**
     * Menentukan apakah password baru tidak memenuhi panjang minimum.
     *
     * @param string   $password password mentah
     * @param int|null $id       ID akun yang diubah, atau null saat membuat baru
     *
     * @return bool true bila password wajib diisi atau terlalu pendek
     */
    private function invalidPassword(string $password, ?int $id): bool
    {
        if ($password === '' && $id !== null) {
            return false;
        }

        return mb_strlen($password) < self::MIN_PASSWORD_LENGTH;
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

    /**
     * Memilih kolom akun yang aman untuk jejak audit.
     *
     * @param array<string, mixed> $values nilai akun mentah
     *
     * @return array<string, mixed> nilai audit tanpa hash password
     */
    private function auditValues(array $values): array
    {
        $audit = array_intersect_key($values, array_flip(self::AUDIT_FIELDS));

        if (isset($values['password_hash'])) {
            $audit['password'] = 'diubah';
        }

        return $audit;
    }
}
