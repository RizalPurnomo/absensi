<?php

declare(strict_types=1);

namespace App\Controllers\Report;

use App\Controllers\BaseController;
use App\Libraries\CsvResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Config\App;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Menampilkan Summary Report payroll per pegawai dan subtotal departemen.
 *
 * Layer: Controller. Filter bulan/rentang, agregasi metrik, dan subtotal
 * diserahkan ke `SummaryReportService`; controller hanya membaca query string,
 * memaksa departemen supervisor dari sesi, dan memilih data untuk view.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.1, §7.2, dan §7.4.
 */
final class SummaryReportController extends BaseController
{
    /** Role yang hanya boleh melihat departemennya sendiri. */
    private const ROLE_SUPERVISOR = 'supervisor';

    /**
     * Menampilkan Summary Report untuk bulan atau rentang periode payroll.
     *
     * @return string HTML halaman Summary Report
     */
    public function index(): string
    {
        $isSupervisor = $this->isSupervisor();
        $departmentId = $isSupervisor ? $this->scopeDepartmentId() : $this->selectedDepartmentId();
        $result       = Services::summaryReportService()->report(
            $this->getString('mode'),
            $this->getString('month'),
            $this->getString('period_start'),
            $this->getString('period_end'),
            $departmentId,
            $this->now(),
        );

        return view('reports/summary/index', [
            'mode'           => $result['mode'],
            'month'          => $result['month'],
            'periodStart'    => $result['periodStart'],
            'periodEnd'      => $result['periodEnd'],
            'periodInvalid'  => $result['periodInvalid'],
            'departmentId'   => $result['departmentId'],
            'departmentName' => $result['departmentName'],
            'departments'    => $isSupervisor ? [] : $result['departments'],
            'groups'         => $result['groups'],
            'isSupervisor'   => $isSupervisor,
        ]);
    }

    /**
     * Mengunduh rekap payroll periode terpilih sebagai CSV.
     *
     * Subtotal departemen disisipkan sebagai baris tersendiri sesuai laporan.
     * Departemen supervisor tetap dipaksa dari sesi sebelum filter diteruskan.
     *
     * @return ResponseInterface respons unduhan CSV
     */
    public function export(): ResponseInterface
    {
        $isSupervisor = $this->isSupervisor();
        $departmentId = $isSupervisor ? $this->scopeDepartmentId() : $this->selectedDepartmentId();

        return CsvResponse::fromExport(Services::summaryReportService()->export(
            $this->getString('mode'),
            $this->getString('month'),
            $this->getString('period_start'),
            $this->getString('period_end'),
            $departmentId,
            $this->now(),
        ));
    }

    /**
     * Menentukan batas departemen yang boleh dilihat supervisor.
     *
     * Nilai `0` berarti supervisor tidak memiliki departemen sehingga tidak
     * boleh menerima baris mana pun.
     *
     * @return int ID departemen supervisor, atau 0 bila tidak ada
     */
    private function scopeDepartmentId(): int
    {
        return (int) ($this->currentUser()['department_id'] ?? 0);
    }

    /**
     * Mengambil filter departemen admin/HR dari query string.
     *
     * @return int|null ID departemen positif, atau null untuk semua
     */
    private function selectedDepartmentId(): ?int
    {
        $departmentId = (int) $this->request->getGet('department');

        return $departmentId > 0 ? $departmentId : null;
    }

    /**
     * Menandakan apakah pengguna saat ini berperan supervisor.
     *
     * @return bool true bila role pengguna `supervisor`
     */
    private function isSupervisor(): bool
    {
        return (string) ($this->currentUser()['role'] ?? '') === self::ROLE_SUPERVISOR;
    }

    /**
     * Mengambil data pengguna dari sesi login.
     *
     * @return array<string, mixed> data sesi pengguna, atau array kosong
     */
    private function currentUser(): array
    {
        $user = Services::auth()->currentUser();

        return is_array($user) ? $user : [];
    }

    /**
     * Mengambil satu parameter query string berupa string.
     *
     * @param string $name nama parameter query
     *
     * @return string|null nilai string, atau null bila tidak ada/bukan string
     */
    private function getString(string $name): ?string
    {
        $value = $this->request->getGet($name);

        return is_string($value) ? $value : null;
    }

    /**
     * Membuat waktu sekarang pada zona waktu aplikasi.
     *
     * @return DateTimeImmutable waktu aplikasi (`Asia/Jakarta`)
     */
    private function now(): DateTimeImmutable
    {
        $app = config(App::class);

        return new DateTimeImmutable('now', new DateTimeZone($app->appTimezone));
    }
}
