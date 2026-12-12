<?php

declare(strict_types=1);

namespace App\Controllers\Master;

use App\Controllers\BaseController;
use App\Domain\ExceptionType\ExceptionTypeDeleteResult;
use App\Domain\ExceptionType\ExceptionTypeSaveResult;
use App\Domain\ExceptionType\ExceptionTypeStatusResult;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Mengelola master jenis exception dari halaman admin/HR.
 *
 * Layer: Controller. Daftar, form, status, dan hapus hanya meneruskan input
 * tervalidasi ke `ExceptionTypeService`; aturan keunikan kode, batas kolom, dan
 * syarat hapus berada di service/domain.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-5 dan docs/UI_REPORTS.md bagian 7.1.
 */
final class ExceptionTypeController extends BaseController
{
    /** Aturan validasi form jenis exception. */
    private const RULES = [
        'code'                => 'required|max_length[20]|regex_match[/^[A-Za-z0-9_.-]+$/]',
        'name'                => 'required|max_length[100]',
        'counts_as_present'   => 'required|in_list[0,1]',
        'is_paid'             => 'required|in_list[0,1]',
        'requires_attachment' => 'required|in_list[0,1]',
        'is_active'           => 'required|in_list[0,1]',
    ];

    /**
     * Menampilkan daftar jenis exception dengan pencarian, filter status, dan paginasi.
     *
     * @return string HTML halaman daftar jenis exception
     */
    public function index(): string
    {
        $search  = trim((string) $this->request->getGet('q'));
        $status  = $this->selectedStatus();
        $page    = max(1, (int) $this->request->getGet('page'));
        $perPage = (int) config(Pager::class)->perPage;
        $result  = Services::exceptionTypeService()->list($search, $status, $page, $perPage);

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('exception_types/index', [
            'items'  => $result['items'],
            'total'  => $result['total'],
            'search' => $search,
            'status' => $status,
            'pager'  => $pager,
        ]);
    }

    /**
     * Menampilkan form jenis exception baru.
     *
     * @return string HTML form jenis exception
     */
    public function new(): string
    {
        return $this->renderForm(null);
    }

    /**
     * Menyimpan jenis exception baru setelah validasi server.
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     */
    public function create(): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return $this->backToForm('exceptions/types/new');
        }

        $result = Services::exceptionTypeService()->create(
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result !== ExceptionTypeSaveResult::Saved) {
            return $this->backToForm('exceptions/types/new', $this->saveErrorMessage($result));
        }

        return redirect()
            ->to(site_url('exceptions/types'))
            ->with('success', 'Jenis exception berhasil ditambahkan.');
    }

    /**
     * Menampilkan form perubahan jenis exception.
     *
     * @param int $id ID jenis exception
     *
     * @return string HTML form jenis exception
     *
     * @throws PageNotFoundException bila jenis exception tidak ditemukan
     */
    public function edit(int $id): string
    {
        $type = Services::exceptionTypeService()->find($id);

        if ($type === null) {
            throw PageNotFoundException::forPageNotFound('Jenis exception tidak ditemukan.');
        }

        return $this->renderForm($type);
    }

    /**
     * Menyimpan perubahan jenis exception setelah validasi server.
     *
     * @param int $id ID jenis exception
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     *
     * @throws PageNotFoundException bila jenis exception tidak ditemukan
     */
    public function update(int $id): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return $this->backToForm('exceptions/types/' . $id . '/edit');
        }

        $result = Services::exceptionTypeService()->update(
            $id,
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === ExceptionTypeSaveResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Jenis exception tidak ditemukan.');
        }

        if ($result !== ExceptionTypeSaveResult::Saved) {
            return $this->backToForm('exceptions/types/' . $id . '/edit', $this->saveErrorMessage($result));
        }

        return redirect()
            ->to(site_url('exceptions/types'))
            ->with('success', 'Jenis exception berhasil diperbarui.');
    }

    /**
     * Menonaktifkan jenis exception tanpa menghapus histori pemakaiannya.
     *
     * @param int $id ID jenis exception
     *
     * @return RedirectResponse pengalihan kembali ke daftar jenis exception
     *
     * @throws PageNotFoundException bila jenis exception tidak ditemukan
     */
    public function deactivate(int $id): RedirectResponse
    {
        return $this->changeStatus($id, false);
    }

    /**
     * Mengaktifkan kembali jenis exception yang sebelumnya dinonaktifkan.
     *
     * @param int $id ID jenis exception
     *
     * @return RedirectResponse pengalihan kembali ke daftar jenis exception
     *
     * @throws PageNotFoundException bila jenis exception tidak ditemukan
     */
    public function activate(int $id): RedirectResponse
    {
        return $this->changeStatus($id, true);
    }

    /**
     * Menghapus jenis exception yang belum pernah dipakai.
     *
     * @param int $id ID jenis exception
     *
     * @return RedirectResponse pengalihan kembali ke daftar jenis exception
     *
     * @throws PageNotFoundException bila jenis exception tidak ditemukan
     */
    public function delete(int $id): RedirectResponse
    {
        $result = Services::exceptionTypeService()->delete(
            $id,
            $this->now(),
            $this->auditActor(),
        );

        if ($result === ExceptionTypeDeleteResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Jenis exception tidak ditemukan.');
        }

        if ($result === ExceptionTypeDeleteResult::InUse) {
            return redirect()
                ->to(site_url('exceptions/types'))
                ->with('error', 'Jenis exception sudah dipakai pengajuan atau kehadiran sehingga tidak dapat dihapus. Nonaktifkan jenis ini sebagai gantinya.');
        }

        return redirect()
            ->to(site_url('exceptions/types'))
            ->with('success', 'Jenis exception berhasil dihapus.');
    }

    /**
     * Mengubah status aktif jenis exception dan menyiapkan umpan balik.
     *
     * @param int  $id       ID jenis exception
     * @param bool $isActive true untuk mengaktifkan
     *
     * @return RedirectResponse pengalihan kembali ke daftar jenis exception
     *
     * @throws PageNotFoundException bila jenis exception tidak ditemukan
     */
    private function changeStatus(int $id, bool $isActive): RedirectResponse
    {
        $result = Services::exceptionTypeService()->setStatus(
            $id,
            $isActive,
            $this->now(),
            $this->auditActor(),
        );

        if ($result === ExceptionTypeStatusResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Jenis exception tidak ditemukan.');
        }

        return redirect()
            ->to(site_url('exceptions/types'))
            ->with('success', $isActive ? 'Jenis exception berhasil diaktifkan.' : 'Jenis exception berhasil dinonaktifkan.');
    }

    /**
     * Merender form tambah atau ubah jenis exception.
     *
     * @param array<string, mixed>|null $type baris jenis exception, atau null untuk tambah
     *
     * @return string HTML form jenis exception
     */
    private function renderForm(?array $type): string
    {
        return view('exception_types/form', [
            'type'   => $type,
            'isEdit' => $type !== null,
        ]);
    }

    /**
     * Mengambil nilai form jenis exception dari request.
     *
     * Checkbox selalu mengirim nilai `0` atau `1` lewat input tersembunyi
     * sehingga nilai lama tetap dapat dipertahankan.
     *
     * @return array<string, mixed> nilai mentah yang akan dinormalisasi service
     */
    private function formInput(): array
    {
        return [
            'code'                => (string) $this->request->getPost('code'),
            'name'                => (string) $this->request->getPost('name'),
            'counts_as_present'   => (string) $this->request->getPost('counts_as_present'),
            'is_paid'             => (string) $this->request->getPost('is_paid'),
            'requires_attachment' => (string) $this->request->getPost('requires_attachment'),
            'is_active'           => (string) $this->request->getPost('is_active'),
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
     * @param ExceptionTypeSaveResult $result hasil penyimpanan selain Saved/NotFound
     *
     * @return string pesan untuk flash error
     */
    private function saveErrorMessage(ExceptionTypeSaveResult $result): string
    {
        return match ($result) {
            ExceptionTypeSaveResult::DuplicateCode => 'Kode jenis exception sudah digunakan.',
            ExceptionTypeSaveResult::InvalidCode   => 'Kode wajib diisi, maksimal 20 karakter, dan hanya boleh berisi huruf, angka, titik, garis bawah, atau tanda hubung.',
            ExceptionTypeSaveResult::InvalidName   => 'Nama jenis exception wajib diisi dan maksimal 100 karakter.',
            default                                => 'Jenis exception gagal disimpan.',
        };
    }

    /**
     * Memilih status filter yang valid.
     *
     * @return string `active`, `inactive`, atau string kosong untuk semua
     */
    private function selectedStatus(): string
    {
        $status = trim((string) $this->request->getGet('status'));

        return in_array($status, ['active', 'inactive'], true) ? $status : '';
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
