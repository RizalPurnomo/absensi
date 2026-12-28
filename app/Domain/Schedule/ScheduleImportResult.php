<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

/**
 * Ringkasan hasil impor jadwal dari berkas Excel.
 *
 * Layer: Domain. Nilai ini dikembalikan service agar controller dapat
 * menampilkan jumlah sel yang berubah, dilewati, dan rincian kesalahan per
 * baris/tanggal tanpa mengetahui aturan parsing template.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-1 dan docs/BUSINESS_RULES.md §5.
 */
final readonly class ScheduleImportResult
{
    /**
     * @param int                                                                     $applied jumlah sel jadwal yang benar-benar ditulis/diubah
     * @param int                                                                     $skipped jumlah sel terisi yang tidak ditulis karena sudah sesuai atau OFF pada sel kosong
     * @param list<array{line: int, employee: string, date: string, message: string}> $errors  rincian kesalahan per baris/sel atau level file
     */
    public function __construct(
        public int $applied,
        public int $skipped,
        public array $errors,
    ) {
    }

    /**
     * Menandakan apakah impor berakhir tanpa error.
     *
     * @return bool true bila tidak ada error
     */
    public function isClean(): bool
    {
        return $this->errors === [];
    }
}
