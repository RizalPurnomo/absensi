<?php

declare(strict_types=1);

namespace App\Libraries\Schedule;

/**
 * Hasil parsing satu berkas template Excel jadwal.
 *
 * Layer: Library/DTO. Dipakai oleh `ScheduleService` untuk memisahkan parsing
 * struktur file Excel dari aturan bisnis penyimpanan jadwal.
 */
final readonly class ScheduleImportPayload
{
    /**
     * @param string                                                                                                        $month        bulan template `Y-m`
     * @param int|null                                                                                                      $departmentId departemen dari metadata `Departemen ID`, atau null bila baris metadata tidak ada
     * @param list<string>                                                                                                  $dates        daftar tanggal kolom `Y-m-d` yang sudah diurutkan
     * @param list<array{line: int, employee_id: int|null, employee_no: string, name: string, values: array<string, string>}> $rows         baris data pegawai pada sheet
     */
    public function __construct(
        public string $month,
        public ?int $departmentId,
        public array $dates,
        public array $rows,
    ) {
    }
}
