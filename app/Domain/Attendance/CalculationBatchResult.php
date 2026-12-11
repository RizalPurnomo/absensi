<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

/**
 * Ringkasan satu batch kalkulasi kehadiran.
 *
 * Layer: Domain. Objek ini hanya membawa angka hasil pemrosesan antrian agar
 * Command dapat menampilkan ringkasan dan tes dapat memeriksa perilaku worker
 * tanpa membaca database secara langsung.
 */
final readonly class CalculationBatchResult
{
    /**
     * @param int $processed jumlah pasangan yang diambil dari antrian
     * @param int $written   jumlah baris `attendance_daily` yang ditulis
     * @param int $skipped   jumlah pasangan yang dilewati (pegawai tidak dihitung atau baris terkunci)
     */
    public function __construct(
        public int $processed,
        public int $written,
        public int $skipped,
    ) {
    }

    /**
     * Menyusun kalimat ringkasan untuk ditampilkan Command.
     *
     * @return string ringkasan satu baris
     */
    public function describe(): string
    {
        return sprintf(
            '%d pasangan diproses, %d baris ditulis, %d dilewati.',
            $this->processed,
            $this->written,
            $this->skipped,
        );
    }
}
