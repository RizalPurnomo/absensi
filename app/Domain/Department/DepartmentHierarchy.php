<?php

declare(strict_types=1);

namespace App\Domain\Department;

/**
 * Peta hierarki departemen untuk mendeteksi induk melingkar.
 *
 * Layer: Domain (PHP murni, tanpa akses database). Service membangun objek ini
 * dari daftar departemen lalu memakai `wouldCreateCycle()` sebelum menyimpan
 * perubahan, sehingga departemen tidak dapat menjadi induk dirinya sendiri
 * atau turunannya.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-1.
 */
final readonly class DepartmentHierarchy
{
    /**
     * @param array<int, int|null> $parentById pasangan ID departemen => ID induk
     */
    public function __construct(private array $parentById)
    {
    }

    /**
     * Membangun peta hierarki dari baris departemen.
     *
     * @param list<array{id: int|string, parent_id: int|string|null}> $rows baris minimal `id` dan `parent_id`
     *
     * @return self peta hierarki siap pakai
     *
     * Contoh: [['id'=>1,'parent_id'=>null],['id'=>2,'parent_id'=>1]]
     * menghasilkan peta [1 => null, 2 => 1].
     */
    public static function fromRows(array $rows): self
    {
        $parentById = [];

        foreach ($rows as $row) {
            $parentId = $row['parent_id'];

            $parentById[(int) $row['id']] = $parentId === null ? null : (int) $parentId;
        }

        return new self($parentById);
    }

    /**
     * Menentukan apakah pemasangan induk akan membuat lingkaran.
     *
     * Penelusuran berjalan dari calon induk ke atas sampai akar. Lingkaran
     * terdeteksi bila rantai tersebut mencapai departemen yang diubah, atau
     * bila data lama sudah mengandung lingkaran.
     *
     * @param int      $departmentId ID departemen yang diubah
     * @param int|null $parentId     ID calon induk, atau null untuk akar
     *
     * @return bool true bila pemasangan induk harus ditolak
     *
     * Contoh: departemen 2 adalah anak 1; mengubah induk 1 menjadi 2 => true.
     */
    public function wouldCreateCycle(int $departmentId, ?int $parentId): bool
    {
        if ($parentId === null) {
            return false;
        }

        $visited = [];
        $current = $parentId;

        while ($current !== null) {
            if ($current === $departmentId) {
                return true;
            }

            if (isset($visited[$current])) {
                return true;
            }

            $visited[$current] = true;
            $current          = $this->parentById[$current] ?? null;
        }

        return false;
    }
}
