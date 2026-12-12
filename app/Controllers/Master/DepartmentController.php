<?php

declare(strict_types=1);

namespace App\Controllers\Master;

use App\Controllers\BaseController;
use App\Domain\Department\DepartmentDeleteResult;
use App\Domain\Department\DepartmentSaveResult;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Mengelola master departemen dari halaman admin/HR.
 *
 * Layer: Controller. Daftar, form, dan aksi hapus hanya meneruskan input
 * tervalidasi ke `DepartmentService`; aturan hierarki dan syarat hapus berada
 * di service/domain.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-1 dan docs/UI_REPORTS.md A7.1.
 */
final class DepartmentController extends BaseController
{
    /** Aturan validasi dasar form departemen. */
    private const RULES = [
        'code'             => 'required|max_length[20]|regex_match[/^[A-Za-z0-9_.-]+$/]',
        'name'             => 'required|max_length[100]',
        'parent_id'        => 'permit_empty|is_natural_no_zero',
        'head_employee_id' => 'permit_empty|is_natural_no_zero',
    ];

    /**
     * Menampilkan daftar departemen dengan pencarian dan paginasi.
     *
     * @return string HTML halaman daftar departemen
     */
    public function index(): string
    {
        $search  = trim((string) $this->request->getGet('q'));
        $page    = max(1, (int) $this->request->getGet('page'));
        $perPage = (int) config(Pager::class)->perPage;
        $result  = Services::departmentService()->list($search, $page, $perPage);

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('departments/index', [
            'items'  => $result['items'],
            'total'  => $result['total'],
            'search' => $search,
            'pager'  => $pager,
        ]);
    }

    /**
     * Menampilkan form departemen baru.
     *
     * @return string HTML form departemen
     */
    public function new(): string
    {
        return $this->renderForm(null);
    }

    /**
     * Menyimpan departemen baru setelah validasi server.
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     */
    public function create(): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()
                ->to(site_url('departments/new'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $result = Services::departmentService()->create(
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === DepartmentSaveResult::Saved) {
            return redirect()
                ->to(site_url('departments'))
                ->with('success', 'Departemen berhasil ditambahkan.');
        }

        return redirect()
            ->to(site_url('departments/new'))
            ->withInput()
            ->with('error', $this->saveErrorMessage($result));
    }

    /**
     * Menampilkan form perubahan departemen.
     *
     * @param int $id ID departemen
     *
     * @return string HTML form departemen
     *
     * @throws PageNotFoundException bila departemen tidak ditemukan
     */
    public function edit(int $id): string
    {
        $department = Services::departmentService()->find($id);

        if ($department === null) {
            throw PageNotFoundException::forPageNotFound('Departemen tidak ditemukan.');
        }

        return $this->renderForm($department);
    }

    /**
     * Menyimpan perubahan departemen setelah validasi server.
     *
     * @param int $id ID departemen
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     *
     * @throws PageNotFoundException bila departemen tidak ditemukan
     */
    public function update(int $id): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()
                ->to(site_url('departments/' . $id . '/edit'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $result = Services::departmentService()->update(
            $id,
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === DepartmentSaveResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Departemen tidak ditemukan.');
        }

        if ($result === DepartmentSaveResult::Saved) {
            return redirect()
                ->to(site_url('departments'))
                ->with('success', 'Departemen berhasil diperbarui.');
        }

        return redirect()
            ->to(site_url('departments/' . $id . '/edit'))
            ->withInput()
            ->with('error', $this->saveErrorMessage($result));
    }

    /**
     * Menghapus departemen bila tidak dipakai data lain.
     *
     * @param int $id ID departemen
     *
     * @return RedirectResponse pengalihan kembali ke daftar departemen
     *
     * @throws PageNotFoundException bila departemen tidak ditemukan
     */
    public function delete(int $id): RedirectResponse
    {
        $result = Services::departmentService()->delete($id, $this->now(), $this->auditActor());

        if ($result === DepartmentDeleteResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Departemen tidak ditemukan.');
        }

        if ($result !== DepartmentDeleteResult::Deleted) {
            return redirect()
                ->to(site_url('departments'))
                ->with('error', $this->deleteErrorMessage($result));
        }

        return redirect()
            ->to(site_url('departments'))
            ->with('success', 'Departemen berhasil dihapus.');
    }

    /**
     * Merender form tambah atau ubah departemen.
     *
     * @param array<string, mixed>|null $department baris departemen, atau null untuk tambah
     *
     * @return string HTML form departemen
     */
    private function renderForm(?array $department): string
    {
        $options = Services::departmentService()->formOptions();

        return view('departments/form', [
            'department' => $department,
            'isEdit'     => $department !== null,
            'parents'    => $options['parents'],
            'employees'  => $options['employees'],
        ]);
    }

    /**
     * Mengambil nilai form departemen dari request.
     *
     * @return array<string, mixed> nilai mentah yang akan dinormalisasi service
     */
    private function formInput(): array
    {
        return [
            'code'             => (string) $this->request->getPost('code'),
            'name'             => (string) $this->request->getPost('name'),
            'parent_id'        => (string) $this->request->getPost('parent_id'),
            'head_employee_id' => (string) $this->request->getPost('head_employee_id'),
        ];
    }

    /**
     * Menerjemahkan hasil penyimpanan menjadi pesan kesalahan.
     *
     * @param DepartmentSaveResult $result hasil penyimpanan selain Saved/NotFound
     *
     * @return string pesan untuk flash error
     */
    private function saveErrorMessage(DepartmentSaveResult $result): string
    {
        return match ($result) {
            DepartmentSaveResult::DuplicateCode      => 'Kode departemen sudah digunakan.',
            DepartmentSaveResult::InvalidParent      => 'Departemen induk yang dipilih tidak ditemukan.',
            DepartmentSaveResult::ParentCycle        => 'Departemen induk tidak boleh dirinya sendiri atau turunannya.',
            DepartmentSaveResult::InvalidHeadEmployee => 'Kepala departemen yang dipilih tidak ditemukan.',
            default                                   => 'Departemen gagal disimpan.',
        };
    }

    /**
     * Menerjemahkan hasil penghapusan menjadi pesan kesalahan.
     *
     * @param DepartmentDeleteResult $result hasil penghapusan selain Deleted/NotFound
     *
     * @return string pesan untuk flash error
     */
    private function deleteErrorMessage(DepartmentDeleteResult $result): string
    {
        return match ($result) {
            DepartmentDeleteResult::HasChildren  => 'Departemen tidak dapat dihapus karena masih memiliki sub-departemen.',
            DepartmentDeleteResult::HasEmployees => 'Departemen tidak dapat dihapus karena masih memiliki pegawai.',
            DepartmentDeleteResult::HasUsers     => 'Departemen tidak dapat dihapus karena masih dipakai akun pengguna.',
            DepartmentDeleteResult::HasHolidays  => 'Departemen tidak dapat dihapus karena masih dipakai kalender libur.',
            default                              => 'Departemen gagal dihapus.',
        };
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
