<?php

declare(strict_types=1);

namespace App\Controllers\Report;

use App\Controllers\BaseController;
use App\Domain\Attendance\AttendanceStatus;
use App\Libraries\CsvResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Menampilkan Attendance Report harian per periode.
 *
 * Layer: Controller. Periode, filter, dan kolom Keterangan turunan diserahkan
 * ke `AttendanceReportService`; controller hanya membaca query string,
 * memaksa departemen supervisor dari sesi, dan memilih data untuk view.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.1 dan 7.4.
 */
final class AttendanceReportController extends BaseController
{
    /** Role yang hanya boleh melihat departemennya sendiri. */
    private const ROLE_SUPERVISOR = 'supervisor';

    /**
     * Menampilkan Attendance Report dengan filter periode, departemen, pegawai,
     * dan status.
     *
     * @return string HTML halaman Attendance Report
     */
    public function index(): string
    {
        $isSupervisor = $this->isSupervisor();
        $departmentId = $isSupervisor ? $this->scopeDepartmentId() : $this->selectedDepartmentId();
        $page         = max(1, (int) $this->request->getGet('page'));
        $perPage      = (int) config(Pager::class)->perPage;
        $result       = Services::attendanceReportService()->report(
            $this->getString('period_start'),
            $this->getString('period_end'),
            $departmentId,
            $this->selectedEmployeeIds(),
            $this->getString('status'),
            $page,
            $perPage,
            $this->now(),
        );

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('reports/attendance/index', [
            'items'          => $result['items'],
            'total'          => $result['total'],
            'periodStart'    => $result['periodStart'],
            'periodEnd'      => $result['periodEnd'],
            'periodInvalid'  => $result['periodInvalid'],
            'departmentId'   => $result['departmentId'],
            'departmentName' => $result['departmentName'],
            'employeeIds'    => $result['employeeIds'],
            'status'         => $result['status'],
            'departments'    => $isSupervisor ? [] : $result['departments'],
            'employees'      => $result['employees'],
            'statuses'       => AttendanceStatus::cases(),
            'isSupervisor'   => $isSupervisor,
            'pager'          => $pager,
        ]);
    }

    /**
     * Mengunduh Attendance Report periode terpilih sebagai CSV.
     *
     * Departemen supervisor tetap dipaksa dari sesi sebelum filter diteruskan,
     * sehingga berkas tidak dapat memuat departemen lain.
     *
     * @return ResponseInterface respons unduhan CSV
     */
    public function export(): ResponseInterface
    {
        $isSupervisor = $this->isSupervisor();
        $departmentId = $isSupervisor ? $this->scopeDepartmentId() : $this->selectedDepartmentId();

        return CsvResponse::fromExport(Services::attendanceReportService()->export(
            $this->getString('period_start'),
            $this->getString('period_end'),
            $departmentId,
            $this->selectedEmployeeIds(),
            $this->getString('status'),
            $this->now(),
        ));
    }

    /**
     * Membaca daftar ID pegawai terpilih dari `employees[]` atau fallback `employee`.
     *
     * @return list<int> daftar ID pegawai positif yang dipilih
     */
    private function selectedEmployeeIds(): array
    {
        $employees = $this->request->getGet('employees');

        if (is_array($employees)) {
            $ids = [];

            foreach ($employees as $item) {
                if (is_string($item) && ctype_digit($item) && (int) $item > 0) {
                    $ids[] = (int) $item;
                }
            }

            return array_values(array_unique($ids));
        }

        $single = $this->getInt('employee');

        return $single !== null && $single > 0 ? [$single] : [];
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
     * Mengambil satu parameter query string berupa bilangan bulat.
     *
     * @param string $name nama parameter query
     *
     * @return int|null nilai bilangan bulat, atau null bila tidak ada
     */
    private function getInt(string $name): ?int
    {
        $value = $this->getString($name);

        return $value === null || ! ctype_digit($value) ? null : (int) $value;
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
