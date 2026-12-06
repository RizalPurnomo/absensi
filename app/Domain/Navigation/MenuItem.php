<?php

declare(strict_types=1);

namespace App\Domain\Navigation;

use App\Domain\Auth\Role;

/**
 * Satu entri menu navigasi beserta role yang boleh melihatnya.
 *
 * Value object ini murni PHP dan tidak bergantung pada CodeIgniter sehingga
 * aturan visibilitas menu dapat dites tanpa framework.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.1 (menu dan hak akses).
 */
final readonly class MenuItem
{
    /**
     * Membuat entri menu.
     *
     * @param string     $label teks menu yang ditampilkan
     * @param string     $route path route aplikasi, misalnya `/reports/raw`
     * @param list<Role> $roles role yang boleh melihat menu ini
     */
    public function __construct(
        public string $label,
        public string $route,
        public array $roles,
    ) {
    }

    /**
     * Menentukan apakah menu boleh ditampilkan untuk sebuah role.
     *
     * @param Role $role role pengguna yang sedang login
     *
     * @return bool true bila role termasuk daftar role menu
     *
     * Contoh: menu Device dengan role [admin] => false untuk HR.
     */
    public function isVisibleFor(Role $role): bool
    {
        return in_array($role, $this->roles, true);
    }
}
