<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Auth\Role;
use App\Domain\Navigation\MenuItem;

/**
 * Menyusun menu navigasi sesuai role pengguna.
 *
 * Daftar menu mengikuti docs/UI_REPORTS.md §7.1. Service ini hanya mengatur
 * tampilan menu; penegakan hak akses tetap dilakukan RoleFilter pada route.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.1.
 */
final class NavigationService
{
    /**
     * Mengambil menu yang boleh dilihat oleh role tertentu.
     *
     * @param string|null $role nilai kolom `users.role`, atau null untuk tamu
     *
     * @return list<MenuItem> menu terurut sesuai dokumen UI
     *
     * Contoh: itemsFor('hr') tidak memuat menu Device dan Pengguna.
     */
    public function itemsFor(?string $role): array
    {
        $userRole = $role === null ? null : Role::tryFrom($role);

        if ($userRole === null) {
            return [];
        }

        return array_values(array_filter(
            $this->allItems(),
            static fn (MenuItem $item): bool => $item->isVisibleFor($userRole),
        ));
    }

    /**
     * Menentukan apakah sebuah menu aktif untuk path saat ini.
     *
     * Menu dianggap aktif pada path persisnya dan seluruh child path, sehingga
     * `/devices/12` tetap menyorot menu `/devices`.
     *
     * @param string $route       path menu, misalnya `/reports/raw`
     * @param string $currentPath path request saat ini tanpa garis miring awal
     *
     * @return bool true bila menu harus diberi status aktif
     *
     * Contoh: isActive('/reports/raw', 'reports/raw/2026-12') => true.
     */
    public function isActive(string $route, string $currentPath): bool
    {
        $routePath   = trim($route, '/');
        $currentPath = trim($currentPath, '/');

        if ($routePath === '') {
            return $currentPath === '';
        }

        return $currentPath === $routePath || str_starts_with($currentPath, $routePath . '/');
    }

    /**
     * Mendefinisikan seluruh menu aplikasi beserta role yang berhak.
     *
     * @return list<MenuItem> daftar menu lengkap
     */
    private function allItems(): array
    {
        $allRoles = [Role::Admin, Role::Hr, Role::Supervisor];

        return [
            new MenuItem('Dashboard', '/', $allRoles),
            new MenuItem('Device', '/devices', [Role::Admin]),
            new MenuItem('Pegawai Mesin', '/devices/users', [Role::Admin]),
            new MenuItem('Departemen', '/departments', [Role::Admin, Role::Hr]),
            new MenuItem('Pegawai', '/employees', [Role::Admin, Role::Hr]),
            new MenuItem('Kalender Libur', '/holidays', [Role::Admin, Role::Hr]),
            new MenuItem('Shift Kerja', '/shifts', [Role::Admin, Role::Hr]),
            new MenuItem('Exception', '/exceptions', $allRoles),
            new MenuItem('Schedule', '/schedules', $allRoles),
            new MenuItem('Calculate', '/calculate', [Role::Admin, Role::Hr]),
            new MenuItem('Raw Data', '/reports/raw', [Role::Admin, Role::Hr]),
            new MenuItem('Attendance Report', '/reports/attendance', $allRoles),
            new MenuItem('Summary Report', '/reports/summary', $allRoles),
            new MenuItem('Pengaturan', '/settings', [Role::Admin]),
            new MenuItem('Pengguna', '/users', [Role::Admin]),
        ];
    }
}
