<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\Adms\DeviceUserParser;
use App\Libraries\Adms\DeviceUserRecord;
use App\Repositories\AdmsRepository;
use App\Repositories\DeviceUserRepository;
use DateTimeImmutable;

/**
 * Use-case penerimaan data pengguna mesin (`table=USERINFO`).
 *
 * Layer: Service. Parser tetap murni, repository hanya menyimpan, sedangkan
 * service ini menyatukan keduanya: mengurai payload, menautkan PIN ke pegawai
 * yang sudah ada, lalu menyimpan snapshot secara idempoten.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.4 dan §5.5.
 */
final class DeviceUserService
{
    /**
     * @param DeviceUserParser     $parser     parser payload USERINFO
     * @param DeviceUserRepository $repository penyimpanan snapshot pengguna mesin
     * @param AdmsRepository       $adms       akses pemetaan PIN pegawai
     */
    public function __construct(
        private readonly DeviceUserParser $parser,
        private readonly DeviceUserRepository $repository,
        private readonly AdmsRepository $adms,
    ) {
    }

    /**
     * Mengurai dan menyimpan satu body USERINFO dari sebuah device.
     *
     * PIN yang cocok dengan `employees.pin` langsung ditautkan; PIN lain tetap
     * disimpan tanpa `employee_id` agar dapat dipetakan admin pada task
     * berikutnya.
     *
     * @param int               $deviceId ID device pengirim
     * @param string            $body     body request USERINFO
     * @param DateTimeImmutable $now      waktu penerimaan
     *
     * @return array{received: int, rejected: int, inserted: int, updated: int} ringkasan hasil
     *
     * Contoh: body berisi 3 baris valid dan 1 baris rusak => received 3, rejected 1.
     */
    public function ingest(int $deviceId, string $body, DateTimeImmutable $now): array
    {
        $parsed      = $this->parser->parse($body);
        $employeeIds = $this->adms->findEmployeeIdsByPins($this->uniquePins($parsed->records));
        $stored      = $this->repository->storeUsers($deviceId, $parsed->records, $employeeIds, $now);

        return [
            'received' => count($parsed->records),
            'rejected' => count($parsed->rejectedLines),
            'inserted' => $stored['inserted'],
            'updated'  => $stored['updated'],
        ];
    }

    /**
     * Mengambil PIN unik dari daftar record pengguna mesin.
     *
     * @param list<DeviceUserRecord> $records record hasil parsing
     *
     * @return list<string> PIN unik
     */
    private function uniquePins(array $records): array
    {
        return array_values(array_unique(array_map(
            static fn (DeviceUserRecord $record): string => $record->pin,
            $records,
        )));
    }
}
