<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\Auth\Role;
use Config\App;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Menampilkan halaman dashboard setelah pengguna berhasil login.
 *
 * Layer: Controller. Angka kartu disusun `DashboardService`; controller hanya
 * menentukan cakupan departemen supervisor, memilih tautan sesuai role, dan
 * meneruskan ringkasan ke view.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.1, 7.2, dan 7.3.
 */
final class Home extends BaseController
{
    /** Role yang hanya melihat data departemennya sendiri. */
    private const ROLE_SUPERVISOR = Role::Supervisor;

    /**
     * Menampilkan halaman dashboard.
     *
     * @return string HTML halaman awal
     */
    public function index(): string
    {
        $user = Services::auth()->currentUser();
        $role = $this->currentRole($user);

        return view('home', [
            'user'             => $user,
            'summary'          => Services::dashboardService()->summary(
                $this->now(),
                $this->scopeDepartmentId($user, $role),
            ),
            'canViewDevices'   => $role === Role::Admin,
            'canViewCalculate' => $role === Role::Admin || $role === Role::Hr,
        ]);
    }

    /**
     * Membaca role pengguna dari sesi.
     *
     * @param array<string, mixed>|null $user data sesi pengguna
     *
     * @return Role|null role yang dikenali, atau null untuk sesi tanpa role sah
     */
    private function currentRole(?array $user): ?Role
    {
        return $user === null ? null : Role::tryFrom((string) ($user['role'] ?? ''));
    }

    /**
     * Menentukan batas departemen untuk hitungan kehadiran.
     *
     * @param array<string, mixed>|null $user data sesi pengguna
     * @param Role|null                 $role role pengguna saat ini
     *
     * @return int|null ID departemen supervisor (0 bila kosong), atau null untuk semua
     */
    private function scopeDepartmentId(?array $user, ?Role $role): ?int
    {
        if ($role !== self::ROLE_SUPERVISOR) {
            return null;
        }

        return (int) ($user['department_id'] ?? 0);
    }

    /**
     * Membentuk waktu acuan dashboard pada zona aplikasi.
     *
     * @return DateTimeImmutable waktu sekarang di `Asia/Jakarta`
     */
    private function now(): DateTimeImmutable
    {
        $app = config(App::class);

        return new DateTimeImmutable('now', new DateTimeZone($app->appTimezone));
    }
}
