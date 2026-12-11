<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

/**
 * Ringkasan hasil generate jadwal dari pola.
 *
 * Layer: Domain. Nilai ini dipakai command dan controller untuk menampilkan
 * umpan balik jumlah jadwal yang dibuat, diperbarui, dilewati, dan masuk
 * antrian hitung ulang.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-2 dan docs/TASKS.md T-015.
 */
final class PatternGenerationSummary
{
    /**
     * @param int $patterns       jumlah pola yang diproses
     * @param int $inserted       jumlah jadwal baru yang dibuat
     * @param int $updated        jumlah jadwal pola yang diperbarui
     * @param int $skippedExplicit jumlah sel manual/import yang tidak disentuh
     * @param int $enqueued       jumlah pasangan pegawai-tanggal yang diantrikan
     */
    public function __construct(
        public readonly int $patterns,
        public readonly int $inserted,
        public readonly int $updated,
        public readonly int $skippedExplicit,
        public readonly int $enqueued,
    ) {
    }

    /**
     * Membuat ringkasan kosong saat tidak ada pola yang diproses.
     *
     * @return self ringkasan dengan seluruh nilai nol
     */
    public static function empty(): self
    {
        return new self(0, 0, 0, 0, 0);
    }

    /**
     * Menghitung jumlah jadwal yang benar-benar ditulis.
     *
     * @return int jumlah baris baru ditambah baris yang diperbarui
     */
    public function written(): int
    {
        return $this->inserted + $this->updated;
    }

    /**
     * Menyusun kalimat ringkas untuk umpan balik pengguna.
     *
     * @return string ringkasan berbahasa Indonesia
     */
    public function describe(): string
    {
        return $this->inserted . ' dibuat, ' . $this->updated . ' diperbarui, '
            . $this->skippedExplicit . ' dilewati (manual/import), '
            . $this->enqueued . ' masuk antrian.';
    }
}
