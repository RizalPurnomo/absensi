<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Audit\AuditActor;
use App\Domain\ExceptionType\ExceptionTypeDeleteResult;
use App\Domain\ExceptionType\ExceptionTypeSaveResult;
use App\Domain\ExceptionType\ExceptionTypeStatusResult;
use App\Repositories\ExceptionTypeRepository;
use DateTimeImmutable;

/**
 * Use-case pengelolaan master jenis exception.
 *
 * Layer: Service. Controller hanya meneruskan input tervalidasi; aturan
 * keunikan kode, batas nama, status aktif, dan syarat hapus berada di sini.
 * Query data dilakukan repository.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5 dan docs/DATABASE.md.
 */
final class ExceptionTypeService
{
    /** Format penyimpanan kolom DATETIME. */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** Batas panjang kolom `exception_types.code`. */
    private const MAX_CODE_LENGTH = 20;

    /** Batas panjang kolom `exception_types.name`. */
    private const MAX_NAME_LENGTH = 100;

    /** Pola kode yang aman dipakai pada antarmuka dan ekspor. */
    private const CODE_PATTERN = '/^[A-Za-z0-9_.-]+$/';

    /**
     * @param ExceptionTypeRepository $repository akses data jenis exception
     * @param AuditService            $audit      pencatat jejak audit perubahan
     */
    public function __construct(
        private readonly ExceptionTypeRepository $repository,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * Mengambil satu halaman jenis exception beserta filter status.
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
     * Mencari satu jenis exception untuk halaman ubah.
     *
     * @param int $id ID jenis exception
     *
     * @return array<string, mixed>|null baris jenis exception, atau null bila tidak ada
     */
    public function find(int $id): ?array
    {
        return $this->repository->findById($id);
    }

    /**
     * Membuat jenis exception baru.
     *
     * @param array<string, mixed> $input data form jenis exception
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return ExceptionTypeSaveResult hasil penyimpanan
     *
     * Contoh: kode `SAKIT` dan nama `Sakit` => Saved.
     */
    public function create(
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): ExceptionTypeSaveResult {
        return $this->persist(null, $input, $now, $actor ?? AuditActor::system());
    }

    /**
     * Mengubah jenis exception yang sudah ada.
     *
     * @param int                  $id    ID jenis exception
     * @param array<string, mixed> $input data form
     * @param DateTimeImmutable    $now   waktu penyimpanan
     * @param AuditActor|null      $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return ExceptionTypeSaveResult hasil perubahan
     */
    public function update(
        int $id,
        array $input,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): ExceptionTypeSaveResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return ExceptionTypeSaveResult::NotFound;
        }

        return $this->persist($id, $input, $now, $actor ?? AuditActor::system(), $existing);
    }

    /**
     * Mengubah status aktif jenis exception tanpa menghapusnya.
     *
     * @param int               $id       ID jenis exception
     * @param bool              $isActive true untuk mengaktifkan
     * @param DateTimeImmutable $now      waktu perubahan
     * @param AuditActor|null   $actor    pelaku perubahan, atau null untuk proses sistem
     *
     * @return ExceptionTypeStatusResult hasil perubahan status
     */
    public function setStatus(
        int $id,
        bool $isActive,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): ExceptionTypeStatusResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return ExceptionTypeStatusResult::NotFound;
        }

        $this->repository->setActive($id, $isActive, $now->format(self::DATETIME_FORMAT));
        $this->audit->updated(
            'exception_types',
            $id,
            ['is_active' => $existing['is_active'] ?? null],
            ['is_active' => $isActive ? 1 : 0],
            $actor ?? AuditActor::system(),
            $now,
        );

        return ExceptionTypeStatusResult::Updated;
    }

    /**
     * Menghapus jenis exception bila belum dipakai pengajuan/kehadiran.
     *
     * Aturan bisnis: jenis exception yang sudah dipakai hanya boleh
     * dinonaktifkan.
     *
     * @param int               $id    ID jenis exception
     * @param DateTimeImmutable $now   waktu penghapusan
     * @param AuditActor|null   $actor pelaku perubahan, atau null untuk proses sistem
     *
     * @return ExceptionTypeDeleteResult hasil penghapusan
     */
    public function delete(
        int $id,
        DateTimeImmutable $now,
        ?AuditActor $actor = null,
    ): ExceptionTypeDeleteResult {
        $existing = $this->repository->findById($id);

        if ($existing === null) {
            return ExceptionTypeDeleteResult::NotFound;
        }

        if ($this->repository->isInUse($id)) {
            return ExceptionTypeDeleteResult::InUse;
        }

        $this->repository->delete($id);
        $this->audit->deleted(
            'exception_types',
            $id,
            array_intersect_key(
                $existing,
                array_flip([
                    'code',
                    'name',
                    'counts_as_present',
                    'is_paid',
                    'requires_attachment',
                    'is_active',
                ]),
            ),
            $actor ?? AuditActor::system(),
            $now,
        );

        return ExceptionTypeDeleteResult::Deleted;
    }

    /**
     * Memvalidasi input lalu menyimpan jenis exception baru atau perubahan.
     *
     * @param int|null             $id       ID yang diubah, atau null untuk membuat baru
     * @param array<string, mixed> $input    data form
     * @param DateTimeImmutable    $now      waktu penyimpanan
     * @param AuditActor           $actor    pelaku perubahan
     * @param array<string, mixed>|null $existing baris lama saat mengubah
     *
     * @return ExceptionTypeSaveResult hasil validasi dan penyimpanan
     */
    private function persist(
        ?int $id,
        array $input,
        DateTimeImmutable $now,
        AuditActor $actor,
        ?array $existing = null,
    ): ExceptionTypeSaveResult {
        $code = trim((string) ($input['code'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));

        if (! $this->isValidCode($code)) {
            return ExceptionTypeSaveResult::InvalidCode;
        }

        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return ExceptionTypeSaveResult::InvalidName;
        }

        if ($this->repository->codeExists($code, $id)) {
            return ExceptionTypeSaveResult::DuplicateCode;
        }

        $data = [
            'code'                => $code,
            'name'                => $name,
            'counts_as_present'   => $this->toBool($input['counts_as_present'] ?? false) ? 1 : 0,
            'is_paid'             => $this->toBool($input['is_paid'] ?? false) ? 1 : 0,
            'requires_attachment' => $this->toBool($input['requires_attachment'] ?? false) ? 1 : 0,
            'is_active'           => $this->toBool($input['is_active'] ?? false) ? 1 : 0,
        ];

        if ($id === null) {
            $newId = $this->repository->insert(
                $data + ['created_at' => $now->format(self::DATETIME_FORMAT)],
            );
            $this->audit->created('exception_types', $newId, $data, $actor, $now);

            return ExceptionTypeSaveResult::Saved;
        }

        $this->repository->update($id, $data + ['updated_at' => $now->format(self::DATETIME_FORMAT)]);
        $this->audit->updated('exception_types', $id, $existing ?? [], $data, $actor, $now);

        return ExceptionTypeSaveResult::Saved;
    }

    /**
     * Memeriksa kode wajib, panjang, dan polanya.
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
}
