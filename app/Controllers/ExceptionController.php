<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\EmployeeException\EmployeeExceptionDeleteResult;
use App\Domain\EmployeeException\EmployeeExceptionSaveResult;
use App\Domain\EmployeeException\EmployeeExceptionStatusResult;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Mengelola pengajuan dan approval exception pegawai.
 *
 * Layer: Controller. Halaman daftar dan form hanya meneruskan input
 * tervalidasi ke `EmployeeExceptionService`; aturan tanggal, exception parsial,
 * larangan tumpang tindih, pembatasan departemen supervisor, dan antrian
 * hitung ulang berada di service/repository.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5, docs/BUSINESS_RULES.md bagian 5, dan
 * docs/UI_REPORTS.md bagian 7.1.
 */
final class ExceptionController extends BaseController
{
    /** Role yang hanya boleh mengakses departemennya sendiri. */
    private const ROLE_SUPERVISOR = 'supervisor';

    /** Aturan validasi form pengajuan exception. */
    private const RULES = [
        'employee_id'       => 'required|is_natural_no_zero',
        'exception_type_id' => 'required|is_natural_no_zero',
        'start_date'        => 'required|regex_match[/^\d{4}-\d{2}-\d{2}$/]',
        'end_date'          => 'required|regex_match[/^\d{4}-\d{2}-\d{2}$/]',
        'start_time'        => 'permit_empty|regex_match[/^\d{2}:\d{2}$/]',
        'end_time'          => 'permit_empty|regex_match[/^\d{2}:\d{2}$/]',
        'reason'            => 'permit_empty|max_length[255]',
    ];

    /**
     * Menampilkan daftar pengajuan exception dengan filter dan paginasi.
     *
     * Supervisor hanya menerima baris departemennya karena filter departemen
     * dipaksa dari sesi, bukan dari query string.
     *
     * @return string HTML halaman daftar pengajuan exception
     */
    public function index(): string
    {
        $search  = trim((string) $this->request->getGet('q'));
        $typeId  = max(0, (int) $this->request->getGet('type'));
        $status  = $this->selectedStatus();
        $page    = max(1, (int) $this->request->getGet('page'));
        $perPage = (int) config(Pager::class)->perPage;
        $scope   = $this->selectedDepartmentId();
        $result  = Services::employeeExceptionService()->list(
            $search,
            $typeId,
            $status,
            $scope,
            $page,
            $perPage,
        );

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('exceptions/index', [
            'items'           => $result['items'],
            'total'           => $result['total'],
            'search'          => $search,
            'typeId'          => $typeId,
            'status'          => $status,
            'types'           => Services::employeeExceptionService()->typeOptions(),
            'departments'     => $this->isSupervisor()
                ? []
                : Services::employeeExceptionService()->departmentOptions(),
            'scopeDepartment' => $scope,
            'isSupervisor'    => $this->isSupervisor(),
            'pager'           => $pager,
        ]);
    }

    /**
     * Menampilkan form pengajuan exception baru.
     *
     * @return string HTML form pengajuan exception
     */
    public function new(): string
    {
        return $this->renderForm(null);
    }

    /**
     * Menyimpan pengajuan exception baru berstatus pending.
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     */
    public function create(): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return $this->backToForm('exceptions/new');
        }

        $result = Services::employeeExceptionService()->create(
            $this->formInput(),
            $this->scopeDepartmentId(),
            $this->now(),
        );

        if ($result !== EmployeeExceptionSaveResult::Saved) {
            return $this->backToForm('exceptions/new', $this->saveErrorMessage($result));
        }

        return redirect()
            ->to(site_url('exceptions'))
            ->with('success', 'Pengajuan exception berhasil disimpan dan menunggu approval.');
    }

    /**
     * Menampilkan form perubahan pengajuan exception.
     *
     * @param int $id ID pengajuan
     *
     * @return string HTML form pengajuan exception
     *
     * @throws PageNotFoundException bila pengajuan tidak ditemukan atau di luar wewenang
     */
    public function edit(int $id): string
    {
        $exception = Services::employeeExceptionService()->find($id, $this->scopeDepartmentId());

        if ($exception === null) {
            throw PageNotFoundException::forPageNotFound('Pengajuan exception tidak ditemukan.');
        }

        return $this->renderForm($exception);
    }

    /**
     * Menyimpan perubahan pengajuan exception.
     *
     * @param int $id ID pengajuan
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     *
     * @throws PageNotFoundException bila pengajuan tidak ditemukan atau di luar wewenang
     */
    public function update(int $id): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return $this->backToForm('exceptions/' . $id . '/edit');
        }

        $result = Services::employeeExceptionService()->update(
            $id,
            $this->formInput(),
            $this->scopeDepartmentId(),
            $this->now(),
        );

        if ($result === EmployeeExceptionSaveResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Pengajuan exception tidak ditemukan.');
        }

        if ($result !== EmployeeExceptionSaveResult::Saved) {
            return $this->backToForm('exceptions/' . $id . '/edit', $this->saveErrorMessage($result));
        }

        return redirect()
            ->to(site_url('exceptions'))
            ->with('success', 'Pengajuan exception berhasil diperbarui.');
    }

    /**
     * Menyetujui pengajuan lalu mengantrekan seluruh hari terdampak.
     *
     * @param int $id ID pengajuan
     *
     * @return RedirectResponse pengalihan kembali ke daftar
     *
     * @throws PageNotFoundException bila pengajuan tidak ditemukan atau di luar wewenang
     */
    public function approve(int $id): RedirectResponse
    {
        $result = Services::employeeExceptionService()->approve(
            $id,
            $this->currentUserId(),
            $this->scopeDepartmentId(),
            $this->now(),
        );

        if ($result === EmployeeExceptionStatusResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Pengajuan exception tidak ditemukan.');
        }

        if ($result === EmployeeExceptionStatusResult::Overlap) {
            return redirect()
                ->to(site_url('exceptions'))
                ->with('error', 'Pengajuan tidak dapat disetujui karena bertumpang tindih dengan exception yang sudah disetujui untuk pegawai yang sama.');
        }

        return redirect()
            ->to(site_url('exceptions'))
            ->with('success', 'Pengajuan exception disetujui dan hari terdampak masuk antrian hitung ulang.');
    }

    /**
     * Menolak pengajuan exception.
     *
     * @param int $id ID pengajuan
     *
     * @return RedirectResponse pengalihan kembali ke daftar
     *
     * @throws PageNotFoundException bila pengajuan tidak ditemukan atau di luar wewenang
     */
    public function reject(int $id): RedirectResponse
    {
        $result = Services::employeeExceptionService()->reject(
            $id,
            $this->scopeDepartmentId(),
            $this->now(),
        );

        if ($result === EmployeeExceptionStatusResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Pengajuan exception tidak ditemukan.');
        }

        return redirect()
            ->to(site_url('exceptions'))
            ->with('success', 'Pengajuan exception ditolak.');
    }

    /**
     * Menghapus pengajuan exception.
     *
     * @param int $id ID pengajuan
     *
     * @return RedirectResponse pengalihan kembali ke daftar
     *
     * @throws PageNotFoundException bila pengajuan tidak ditemukan atau di luar wewenang
     */
    public function delete(int $id): RedirectResponse
    {
        $result = Services::employeeExceptionService()->delete(
            $id,
            $this->scopeDepartmentId(),
            $this->now(),
        );

        if ($result === EmployeeExceptionDeleteResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Pengajuan exception tidak ditemukan.');
        }

        return redirect()
            ->to(site_url('exceptions'))
            ->with('success', 'Pengajuan exception berhasil dihapus.');
    }

    /**
     * Merender form tambah atau ubah pengajuan exception.
     *
     * @param array<string, mixed>|null $exception baris pengajuan, atau null untuk tambah
     *
     * @return string HTML form pengajuan exception
     */
    private function renderForm(?array $exception): string
    {
        $scope            = $this->scopeDepartmentId();
        $includeEmployee  = $exception === null ? null : (int) ($exception['employee_id'] ?? 0);
        $includeType      = $exception === null ? null : (int) ($exception['exception_type_id'] ?? 0);

        return view('exceptions/form', [
            'exception' => $exception,
            'isEdit'    => $exception !== null,
            'employees' => Services::employeeExceptionService()->employeeOptions($scope, $includeEmployee),
            'types'     => Services::employeeExceptionService()->typeOptions($includeType),
        ]);
    }

    /**
     * Mengambil nilai form pengajuan dari request.
     *
     * @return array<string, mixed> nilai mentah yang akan dinormalisasi service
     */
    private function formInput(): array
    {
        return [
            'employee_id'       => (string) $this->request->getPost('employee_id'),
            'exception_type_id' => (string) $this->request->getPost('exception_type_id'),
            'start_date'        => (string) $this->request->getPost('start_date'),
            'end_date'          => (string) $this->request->getPost('end_date'),
            'start_time'        => (string) $this->request->getPost('start_time'),
            'end_time'          => (string) $this->request->getPost('end_time'),
            'reason'            => (string) $this->request->getPost('reason'),
        ];
    }

    /**
     * Mengalihkan kembali ke form dengan input dan pesan kesalahan.
     *
     * @param string      $path    path form tujuan
     * @param string|null $message pesan kesalahan service, atau null untuk error validasi
     *
     * @return RedirectResponse pengalihan ke form
     */
    private function backToForm(string $path, ?string $message = null): RedirectResponse
    {
        $response = redirect()
            ->to(site_url($path))
            ->withInput();

        if ($message !== null) {
            return $response->with('error', $message);
        }

        return $response->with('errors', $this->validator->getErrors());
    }

    /**
     * Menerjemahkan hasil penyimpanan menjadi pesan kesalahan.
     *
     * @param EmployeeExceptionSaveResult $result hasil penyimpanan selain Saved/NotFound
     *
     * @return string pesan untuk flash error
     */
    private function saveErrorMessage(EmployeeExceptionSaveResult $result): string
    {
        return match ($result) {
            EmployeeExceptionSaveResult::InvalidEmployee => 'Pegawai wajib dipilih dan harus terdaftar.',
            EmployeeExceptionSaveResult::InvalidType     => 'Jenis exception wajib dipilih dan harus aktif.',
            EmployeeExceptionSaveResult::InvalidDate     => 'Tanggal mulai dan selesai wajib berformat YYYY-MM-DD dan valid.',
            EmployeeExceptionSaveResult::InvalidRange    => 'Tanggal selesai tidak boleh lebih awal dari tanggal mulai.',
            EmployeeExceptionSaveResult::InvalidPartial  => 'Pengajuan parsial wajib mengisi kedua jam, tanggal mulai sama dengan tanggal selesai, dan jam selesai lebih besar dari jam mulai.',
            EmployeeExceptionSaveResult::InvalidReason   => 'Alasan maksimal 255 karakter.',
            EmployeeExceptionSaveResult::Overlap         => 'Pengajuan bertumpang tindih dengan exception yang sudah disetujui untuk pegawai yang sama.',
            EmployeeExceptionSaveResult::NotAllowed      => 'Pegawai berada di luar departemen yang menjadi wewenang Anda.',
            default                                      => 'Pengajuan exception gagal disimpan.',
        };
    }

    /**
     * Memilih status filter pengajuan yang valid.
     *
     * @return string `pending`, `approved`, `rejected`, atau string kosong
     */
    private function selectedStatus(): string
    {
        $status = trim((string) $this->request->getGet('status'));

        return in_array($status, ['pending', 'approved', 'rejected'], true) ? $status : '';
    }

    /**
     * Menentukan batas departemen yang boleh diakses pengguna saat ini.
     *
     * @return int|null ID departemen supervisor, atau null untuk admin/HR
     */
    private function scopeDepartmentId(): ?int
    {
        if (! $this->isSupervisor()) {
            return null;
        }

        $departmentId = $this->currentUser()['department_id'] ?? null;

        return $departmentId === null ? 0 : (int) $departmentId;
    }

    /**
     * Memilih filter departemen daftar: dipaksa untuk supervisor, opsional untuk admin/HR.
     *
     * @return int|null ID departemen terpilih, atau null untuk semua departemen
     */
    private function selectedDepartmentId(): ?int
    {
        if ($this->isSupervisor()) {
            return $this->scopeDepartmentId();
        }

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
     * Mengambil ID pengguna yang sedang login untuk pencatat approval.
     *
     * @return int ID pengguna, atau 0 bila sesi tidak memuat ID
     */
    private function currentUserId(): int
    {
        return (int) ($this->currentUser()['id'] ?? 0);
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
