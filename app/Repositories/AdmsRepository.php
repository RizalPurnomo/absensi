<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

/**
 * Akses data untuk endpoint ADMS: device, log mentah, antrian perintah, dan
 * log request.
 *
 * Layer: Repository. Seluruh query ter-bind memakai Query Builder; service di
 * atasnya hanya mengurus urutan use-case. Operasi yang harus atomik (simpan
 * tap beserta stamp) dibungkus transaksi di sini agar service tidak perlu
 * memegang koneksi database.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.3-§5.6 dan docs/DATABASE.md.
 */
final class AdmsRepository
{
    /** Kolom device yang dipakai endpoint ADMS. */
    private const DEVICE_COLUMNS = 'id, serial_number, timezone, status, last_attlog_stamp, last_operlog_stamp';

    /** Jumlah percobaan klaim perintah saat terjadi balapan antar-polling. */
    private const CLAIM_ATTEMPTS = 3;

    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Mencatat satu request ADMS ke `adms_request_logs`.
     *
     * @param string           $serialNumber serial number dari request
     * @param string           $method       metode HTTP, misalnya `GET`
     * @param string           $path         path request, misalnya `/iclock/cdata`
     * @param string|null      $queryString  query string mentah, atau null bila kosong
     * @param string|null      $body         body request, atau null bila kosong
     * @param DateTimeImmutable $now         waktu penerimaan request
     */
    public function insertRequestLog(
        string $serialNumber,
        string $method,
        string $path,
        ?string $queryString,
        ?string $body,
        DateTimeImmutable $now,
    ): void {
        $this->db->table('adms_request_logs')->insert([
            'serial_number' => mb_substr($serialNumber, 0, 50),
            'method'        => mb_substr($method, 0, 10),
            'path'          => mb_substr($path, 0, 100),
            'query_string'  => $queryString === null || $queryString === '' ? null : mb_substr($queryString, 0, 500),
            'body'          => $body === null || $body === '' ? null : $body,
            'created_at'    => $now->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Mencari device berdasarkan serial number.
     *
     * @param string $serialNumber serial number mesin
     *
     * @return array<string, mixed>|null baris device, atau null bila belum terdaftar
     */
    public function findDeviceBySerial(string $serialNumber): ?array
    {
        $row = $this->db->table('devices')
            ->select(self::DEVICE_COLUMNS)
            ->where('serial_number', $serialNumber)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (array) $row;
    }

    /**
     * Mendaftarkan device baru berstatus `pending`.
     *
     * @param string            $serialNumber serial number mesin
     * @param string            $timezone     zona waktu mesin (nama IANA)
     * @param DateTimeImmutable $now          waktu registrasi
     *
     * @return int ID device yang baru dibuat
     */
    public function createDevice(string $serialNumber, string $timezone, DateTimeImmutable $now): int
    {
        $this->db->table('devices')->insert([
            'serial_number' => $serialNumber,
            'name'          => mb_substr($serialNumber, 0, 100),
            'timezone'      => $timezone,
            'status'        => 'pending',
            'created_at'    => $now->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * Memperbarui jejak terakhir device pada setiap request.
     *
     * @param int               $deviceId    ID device
     * @param DateTimeImmutable $now         waktu request diterima
     * @param string|null       $ipAddress   alamat IP mesin, bila diketahui
     * @param string|null       $pushVersion versi push dari mesin, bila diketahui
     */
    public function updateDeviceSeen(
        int $deviceId,
        DateTimeImmutable $now,
        ?string $ipAddress = null,
        ?string $pushVersion = null,
    ): void {
        $values = [
            'last_seen_at' => $now->format('Y-m-d H:i:s'),
            'updated_at'   => $now->format('Y-m-d H:i:s'),
        ];

        if ($ipAddress !== null && trim($ipAddress) !== '') {
            $values['ip_address'] = mb_substr(trim($ipAddress), 0, 45);
        }

        if ($pushVersion !== null && trim($pushVersion) !== '') {
            $values['push_version'] = mb_substr(trim($pushVersion), 0, 20);
        }

        $this->db->table('devices')->where('id', $deviceId)->update($values);
    }

    /**
     * Menyimpan stamp ATTLOG terakhir yang diterima dari mesin.
     *
     * @param int               $deviceId ID device
     * @param string            $stamp    nilai parameter `Stamp`
     * @param DateTimeImmutable $now      waktu pembaruan
     */
    public function updateAttlogStamp(int $deviceId, string $stamp, DateTimeImmutable $now): void
    {
        $this->db->table('devices')->where('id', $deviceId)->update([
            'last_attlog_stamp' => $stamp,
            'updated_at'        => $now->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Memetakan sekumpulan PIN mesin ke ID pegawai.
     *
     * @param list<string> $pins PIN yang muncul pada payload
     *
     * @return array<string, int> peta PIN => ID pegawai
     */
    public function findEmployeeIdsByPins(array $pins): array
    {
        if ($pins === []) {
            return [];
        }

        $rows = $this->db->table('employees')
            ->select('id, pin')
            ->whereIn('pin', $pins)
            ->get()
            ->getResultArray();

        $map = [];

        foreach ($rows as $row) {
            $map[(string) $row['pin']] = (int) $row['id'];
        }

        return $map;
    }

    /**
     * Mengambil waktu tap satu pegawai pada rentang waktu tertentu.
     *
     * Layer: Repository. Dipakai kalkulasi kehadiran untuk membaca `raw_logs`
     * yang sudah dipetakan ke pegawai; baris tanpa `employee_id` tidak ikut.
     *
     * @param int    $employeeId ID pegawai
     * @param string $from       waktu awal inklusif format `Y-m-d H:i:s`
     * @param string $to         waktu akhir inklusif format `Y-m-d H:i:s`
     *
     * @return list<string> waktu tap terurut naik format `Y-m-d H:i:s`
     */
    public function findPunchTimes(int $employeeId, string $from, string $to): array
    {
        $rows = $this->db->table('raw_logs')
            ->select('punch_time')
            ->where('employee_id', $employeeId)
            ->where('punch_time >=', $from)
            ->where('punch_time <=', $to)
            ->orderBy('punch_time', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): string => (string) $row['punch_time'], $rows);
    }

    /**
     * Menandai tap satu pegawai pada satu tanggal sebagai sudah diproses.
     *
     * Penanda dipakai saat aktivasi device agar log yang sudah pernah
     * dikalkulasi tidak diantrikan ulang. Filter tanggal memakai rentang waktu
     * (bukan fungsi `DATE`) supaya indeks `(employee_id, punch_time)` terpakai.
     *
     * @param int               $employeeId ID pegawai
     * @param string            $date       tanggal tap `Y-m-d`
     * @param DateTimeImmutable $now        waktu penandaan
     *
     * @return int jumlah baris `raw_logs` yang diperbarui
     */
    public function markProcessedByDate(int $employeeId, string $date, DateTimeImmutable $now): int
    {
        $this->db->table('raw_logs')
            ->where('employee_id', $employeeId)
            ->where('processed_at', null)
            ->where('punch_time >=', $date . ' 00:00:00')
            ->where('punch_time <=', $date . ' 23:59:59')
            ->update(['processed_at' => $now->format('Y-m-d H:i:s')]);

        return $this->db->affectedRows();
    }

    /**
     * Menyimpan sekumpulan tap dengan `INSERT IGNORE` beserta stamp terakhir.
     *
     * Seluruh operasi berada dalam satu transaksi agar stamp tidak diperbarui
     * bila penyimpanan tap gagal. Duplikat diabaikan oleh unique key
     * (device_id, pin, punch_time).
     *
     * @param list<array<string, mixed>> $rows     baris `raw_logs` yang siap disimpan
     * @param int                        $deviceId ID device pengirim
     * @param string|null                $stamp    stamp yang akan disimpan, atau null
     * @param DateTimeImmutable          $now      waktu penerimaan
     *
     * @return int jumlah baris baru yang benar-benar disimpan
     *
     * @throws RuntimeException bila penyimpanan batch gagal
     */
    public function storePunches(
        array $rows,
        int $deviceId,
        ?string $stamp,
        DateTimeImmutable $now,
    ): int {
        $this->db->transBegin();

        try {
            $inserted = 0;

            if ($rows !== []) {
                $saved = $this->db->table('raw_logs')->ignore(true)->insertBatch($rows);

                if ($saved === false) {
                    throw new RuntimeException('Gagal menyimpan batch raw_logs.');
                }

                $inserted = $this->db->affectedRows();
            }

            if ($stamp !== null) {
                $this->updateAttlogStamp($deviceId, $stamp, $now);
            }

            $this->db->transCommit();

            return $inserted;
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    /**
     * Mengambil perintah `pending` tertua lalu menandainya `sent`.
     *
     * Klaim memakai pembaruan bersyarat `status = pending`; bila perintah
     * sudah diambil proses lain, percobaan diulang untuk perintah berikutnya.
     *
     * @param int               $deviceId ID device yang melakukan polling
     * @param DateTimeImmutable $now      waktu pengambilan
     *
     * @return array{id: int, command_text: string}|null perintah yang diklaim, atau null
     */
    public function claimNextPendingCommand(int $deviceId, DateTimeImmutable $now): ?array
    {
        for ($attempt = 1; $attempt <= self::CLAIM_ATTEMPTS; $attempt++) {
            $row = $this->db->table('device_commands')
                ->select('id, command_text')
                ->where('device_id', $deviceId)
                ->where('status', 'pending')
                ->orderBy('id', 'ASC')
                ->get(1)
                ->getRowArray();

            if ($row === null) {
                return null;
            }

            $claimed = $this->db->table('device_commands')
                ->where('id', (int) $row['id'])
                ->where('status', 'pending')
                ->update([
                    'status'     => 'sent',
                    'sent_at'    => $now->format('Y-m-d H:i:s'),
                    'updated_at' => $now->format('Y-m-d H:i:s'),
                ]);

            if ($claimed && $this->db->affectedRows() === 1) {
                return [
                    'id'           => (int) $row['id'],
                    'command_text' => (string) $row['command_text'],
                ];
            }
        }

        return null;
    }

    /**
     * Menyimpan hasil eksekusi perintah dari mesin.
     *
     * ID perintah dibatasi pada device pengirim agar mesin tidak dapat
     * mengubah status perintah milik mesin lain.
     *
     * @param int               $deviceId   ID device pengirim
     * @param int               $commandId  ID baris `device_commands`
     * @param int               $returnCode kode hasil dari mesin
     * @param string            $status     status baru: `done` atau `failed`
     * @param DateTimeImmutable $now        waktu laporan diterima
     *
     * @return bool true bila ada baris perintah yang diperbarui
     */
    public function updateCommandResult(
        int $deviceId,
        int $commandId,
        int $returnCode,
        string $status,
        DateTimeImmutable $now,
    ): bool {
        $this->db->table('device_commands')
            ->where('id', $commandId)
            ->where('device_id', $deviceId)
            ->update([
                'status'      => $status,
                'return_code' => $returnCode,
                'acked_at'    => $now->format('Y-m-d H:i:s'),
                'updated_at'  => $now->format('Y-m-d H:i:s'),
            ]);

        return $this->db->affectedRows() > 0;
    }

    /**
     * Menghapus log request ADMS yang lebih tua dari batas retensi.
     *
     * @param DateTimeImmutable $threshold waktu paling awal yang dipertahankan (inklusif)
     *
     * @return int jumlah baris `adms_request_logs` yang dihapus
     */
    public function deleteRequestLogsBefore(DateTimeImmutable $threshold): int
    {
        $this->db->table('adms_request_logs')
            ->where('created_at <', $threshold->format('Y-m-d H:i:s'))
            ->delete();

        return $this->db->affectedRows();
    }

    /**
     * Membaca satu nilai pengaturan aplikasi.
     *
     * @param string $key nama kunci pada tabel `settings`
     *
     * @return string|null nilai pengaturan, atau null bila tidak ada
     */
    public function findSetting(string $key): ?string
    {
        $row = $this->db->table('settings')
            ->select('setting_value')
            ->where('setting_key', $key)
            ->get(1)
            ->getRowArray();

        return $row === null ? null : (string) $row['setting_value'];
    }
}
