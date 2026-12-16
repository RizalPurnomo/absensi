<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Device\DeviceStatus;
use App\Repositories\DeviceRepository;
use App\Repositories\DeviceUserRepository;
use App\Repositories\SettingRepository;
use DateTimeImmutable;

/**
 * Use-case sinkronisasi nama pegawai ke mesin absensi.
 *
 * Layer: Service. Service ini hanya memilih baris pengguna mesin yang relevan,
 * menyusun teks perintah lewat `DeviceService`, dan mencatat hasil antrian.
 * Aturan nama efektif dan pengaturan otomatis dipusatkan di sini agar
 * controller tidak berisi logika bisnis.
 *
 * Aturan bisnis: docs/PRD.md FR-DEV-4 dan docs/ADMS_PROTOCOL.md §5.3.
 */
final class EmployeeNameSyncService
{
    /** Kunci pengaturan untuk mengaktifkan sinkronisasi otomatis. */
    public const AUTO_SETTING_KEY = 'employee_name_sync';

    /** Sinkronisasi otomatis aktif bila kunci pengaturan belum tersedia. */
    private const AUTO_ENABLED_BY_DEFAULT = true;

    /**
     * @param DeviceRepository     $devices     antrian perintah mesin
     * @param DeviceUserRepository $deviceUsers snapshot pengguna mesin
     * @param SettingRepository    $settings    pembaca pengaturan otomatis
     */
    public function __construct(
        private readonly DeviceRepository $devices,
        private readonly DeviceUserRepository $deviceUsers,
        private readonly SettingRepository $settings,
    ) {
    }

    /**
     * Mengirim nama efektif pegawai setelah nama yang dipakai mesin berubah.
     *
     * Nama efektif adalah `employees.device_name` bila diisi, jika tidak
     * memakai `employees.name`. Perubahan nama lengkap tidak dikirim saat
     * nama mesin ditetapkan secara eksplisit.
     *
     * Aturan bisnis: docs/DECISIONS.md T-034 (nama efektif dan auto-sync).
     *
     * @param int               $employeeId      ID pegawai yang diubah
     * @param string            $oldEffectiveName nama efektif sebelum perubahan
     * @param string            $newEffectiveName nama efektif sesudah perubahan
     * @param string            $pin             PIN pegawai pada mesin
     * @param DateTimeImmutable $now             waktu perubahan
     *
     * @return int jumlah perintah yang dibuat
     */
    public function syncOnNameChange(
        int $employeeId,
        string $oldEffectiveName,
        string $newEffectiveName,
        string $pin,
        DateTimeImmutable $now,
    ): int {
        if ($employeeId <= 0 || $oldEffectiveName === $newEffectiveName || ! $this->isAutoSyncEnabled()) {
            return 0;
        }

        return $this->queueForPin($pin, $now);
    }

    /**
     * Mengantrikan update nama untuk satu baris pengguna mesin.
     *
     * Baris dilewati bila tidak terhubung ke pegawai atau mesinnya tidak aktif.
     *
     * @param int               $userId ID baris `device_users`
     * @param DateTimeImmutable $now    waktu antrian
     *
     * @return bool true bila satu perintah berhasil dibuat
     */
    public function queueForUser(int $userId, DateTimeImmutable $now): bool
    {
        $user = $this->deviceUsers->findById($userId);

        if ($user === null || $user['employee_id'] === null) {
            return false;
        }

        if ((string) ($user['device_status'] ?? '') !== DeviceStatus::Active->value) {
            return false;
        }

        return $this->queueRow($user, $now);
    }

    /**
     * Mengantrikan update nama untuk seluruh pegawai mesin pada device aktif.
     *
     * Baris tanpa pegawai dan baris pada device nonaktif dilewati.
     *
     * @param DateTimeImmutable $now waktu antrian
     *
     * @return array{users: int, queued: int, skipped: int} ringkasan hasil
     *
     * Contoh: empat baris, dua terhubung pada device aktif => queued 2, skipped 2.
     */
    public function queueAll(DateTimeImmutable $now): array
    {
        $rows   = $this->deviceUsers->findPushableAll();
        $queued = 0;

        foreach ($rows as $row) {
            if ($this->queueRow($row, $now)) {
                $queued++;
            }
        }

        return [
            'users'   => count($rows),
            'queued'  => $queued,
            'skipped' => count($rows) - $queued,
        ];
    }

    /**
     * Menentukan apakah sinkronisasi otomatis diaktifkan.
     *
     * @return bool true bila pengaturan bernilai `1` atau belum tersedia
     */
    private function isAutoSyncEnabled(): bool
    {
        $value = $this->settings->find(self::AUTO_SETTING_KEY);

        return $value === null
            ? self::AUTO_ENABLED_BY_DEFAULT
            : $value === '1';
    }

    /**
     * Mengantrikan update nama untuk seluruh device aktif dengan PIN tertentu.
     *
     * @param string            $pin PIN mesin
     * @param DateTimeImmutable $now waktu antrian
     *
     * @return int jumlah perintah yang dibuat
     */
    private function queueForPin(string $pin, DateTimeImmutable $now): int
    {
        $rows   = $this->deviceUsers->findActiveByPin($pin);
        $queued = 0;

        foreach ($rows as $row) {
            if ($this->queueRow($row, $now)) {
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Membuat satu perintah update nama untuk satu baris pengguna mesin.
     *
     * @param array<string, mixed> $row baris pengguna mesin dari repository
     * @param DateTimeImmutable    $now waktu antrian
     *
     * @return bool true bila perintah dibuat
     */
    private function queueRow(array $row, DateTimeImmutable $now): bool
    {
        $name = $this->effectiveName($row);

        if ($name === '') {
            return false;
        }

        $command   = DeviceService::userUpdateCommand((string) $row['pin'], $name);
        $commandId = $this->devices->insertCommand((int) $row['device_id'], $command, $now);

        $this->deviceUsers->markPushQueued((int) $row['id'], $commandId, $now);

        return true;
    }

    /**
     * Menentukan nama yang dikirim ke mesin dari baris pengguna.
     *
     * @param array<string, mixed> $row baris pengguna mesin dari repository
     *
     * @return string nama efektif, atau string kosong bila tidak tersedia
     */
    private function effectiveName(array $row): string
    {
        $deviceName = trim((string) ($row['employee_device_name'] ?? ''));

        if ($deviceName !== '') {
            return $deviceName;
        }

        return trim((string) ($row['employee_name'] ?? ''));
    }
}
