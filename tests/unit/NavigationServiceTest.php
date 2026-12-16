<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Auth\Role;
use App\Domain\Navigation\MenuItem;
use App\Services\NavigationService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Menguji penyusunan menu berdasarkan role (acceptance T-004).
 *
 * @internal
 */
final class NavigationServiceTest extends CIUnitTestCase
{
    /**
     * Memastikan administrator melihat seluruh menu sesuai UI_REPORTS §7.1.
     */
    public function testAdminSeesAllMenuItems(): void
    {
        self::assertSame([
            'Dashboard',
            'Device',
            'Pegawai Mesin',
            'Departemen',
            'Pegawai',
            'Kalender Libur',
            'Shift Kerja',
            'Exception',
            'Schedule',
            'Calculate',
            'Raw Data',
            'Attendance Report',
            'Summary Report',
            'Pengaturan',
            'Pengguna',
        ], $this->labelsFor('admin'));
    }

    /**
     * Memastikan HR tidak melihat menu khusus administrator.
     */
    public function testHrDoesNotSeeAdminOnlyMenuItems(): void
    {
        $labels = $this->labelsFor('hr');

        self::assertContains('Departemen', $labels);
        self::assertContains('Calculate', $labels);
        self::assertNotContains('Device', $labels);
        self::assertNotContains('Pegawai Mesin', $labels);
        self::assertNotContains('Pengaturan', $labels);
        self::assertNotContains('Pengguna', $labels);
    }

    /**
     * Memastikan supervisor hanya melihat menu operasional dan laporan.
     */
    public function testSupervisorSeesOnlyPermittedMenuItems(): void
    {
        self::assertSame([
            'Dashboard',
            'Exception',
            'Schedule',
            'Attendance Report',
            'Summary Report',
        ], $this->labelsFor('supervisor'));
    }

    /**
     * Memastikan role tidak dikenal atau tamu tidak mendapat menu.
     */
    public function testUnknownRoleAndGuestHaveNoMenu(): void
    {
        $service = new NavigationService();

        self::assertSame([], $service->itemsFor(null));
        self::assertSame([], $service->itemsFor('operator'));
    }

    /**
     * Memastikan menu aktif mengikuti path persis dan child path.
     */
    public function testActiveMenuMatchesRouteAndChildren(): void
    {
        $service = new NavigationService();

        self::assertTrue($service->isActive('/', ''));
        self::assertFalse($service->isActive('/', 'devices'));
        self::assertTrue($service->isActive('/devices', 'devices/12'));
        self::assertTrue($service->isActive('/devices/users', 'devices/users'));
        self::assertTrue($service->isActive('/devices/users', 'devices/users/1/edit'));
        self::assertTrue($service->isActive('/reports/raw', 'reports/raw'));
        self::assertTrue($service->isActive('/reports/raw', 'reports/raw/2026-12'));
        self::assertFalse($service->isActive('/reports/raw', 'reports/attendance'));
    }

    /**
     * Memastikan label role yang tampil di antarmuka sesuai dokumen.
     */
    public function testRoleLabels(): void
    {
        self::assertSame('Admin', Role::Admin->label());
        self::assertSame('HR', Role::Hr->label());
        self::assertSame('Supervisor', Role::Supervisor->label());
    }

    /**
     * Mengambil label menu untuk role tertentu.
     *
     * @param string $role nilai kolom `users.role`
     *
     * @return list<string> label menu terurut
     */
    private function labelsFor(string $role): array
    {
        return array_map(
            static fn (MenuItem $item): string => $item->label,
            (new NavigationService())->itemsFor($role),
        );
    }
}
