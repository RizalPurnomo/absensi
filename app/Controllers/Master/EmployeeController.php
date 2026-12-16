<?php

declare(strict_types=1);

namespace App\Controllers\Master;

use App\Controllers\BaseController;
use App\Domain\Employee\EmployeeSaveResult;
use App\Domain\Employee\EmployeeStatusResult;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Mengelola master pegawai dari halaman admin/HR.
 *
 * Layer: Controller. Daftar, form, aksi status, dan impor CSV hanya meneruskan
 * input tervalidasi ke `EmployeeService`; aturan keunikan, departemen, dan
 * pemrosesan baris impor berada di service/domain.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-2 dan docs/UI_REPORTS.md §7.1.
 */
final class EmployeeController extends BaseController
{
    /** Ukuran maksimum berkas CSV impor (2 MB). */
    private const MAX_IMPORT_BYTES = 2 * 1024 * 1024;

    /** Ekstensi berkas impor yang diterima. */
    private const IMPORT_EXTENSION = 'csv';

    /** Tipe MIME yang diterima untuk berkas CSV. */
    private const IMPORT_MIME_TYPES = [
        'text/csv',
        'text/plain',
        'application/csv',
        'application/vnd.ms-excel',
    ];

    /** Aturan validasi form pegawai. */
    private const RULES = [
        'employee_no'   => 'required|max_length[30]',
        'pin'           => 'required|max_length[20]|regex_match[/^[A-Za-z0-9_-]{1,20}$/]',
        'nik'           => 'permit_empty|max_length[20]',
        'name'          => 'required|max_length[150]',
        'device_name'   => 'permit_empty|max_length[150]',
        'department_id' => 'required|is_natural_no_zero',
        'position'      => 'permit_empty|max_length[100]',
        'join_date'     => 'permit_empty|valid_date[Y-m-d]',
        'resign_date'   => 'permit_empty|valid_date[Y-m-d]',
    ];

    /**
     * Menampilkan daftar pegawai dengan pencarian dan filter.
     *
     * @return string HTML halaman daftar pegawai
     */
    public function index(): string
    {
        $search       = trim((string) $this->request->getGet('q'));
        $status       = $this->selectedStatus();
        $departmentId = max(0, (int) $this->request->getGet('department_id'));
        $page         = max(1, (int) $this->request->getGet('page'));
        $perPage      = (int) config(Pager::class)->perPage;
        $service      = Services::employeeService();
        $result       = $service->list($search, $status, $departmentId, $page, $perPage);

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('employees/index', [
            'items'        => $result['items'],
            'total'        => $result['total'],
            'search'       => $search,
            'status'       => $status,
            'departmentId' => $departmentId,
            'departments'  => $service->formOptions(),
            'pager'        => $pager,
        ]);
    }

    /**
     * Menampilkan form pegawai baru.
     *
     * @return string HTML form pegawai
     */
    public function new(): string
    {
        return $this->renderForm(null);
    }

    /**
     * Menyimpan pegawai baru setelah validasi server.
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     */
    public function create(): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()
                ->to(site_url('employees/new'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $result = Services::employeeService()->create(
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === EmployeeSaveResult::Saved) {
            return redirect()
                ->to(site_url('employees'))
                ->with('success', 'Pegawai berhasil ditambahkan.');
        }

        return redirect()
            ->to(site_url('employees/new'))
            ->withInput()
            ->with('error', $this->saveErrorMessage($result));
    }

    /**
     * Menampilkan form perubahan pegawai.
     *
     * @param int $id ID pegawai
     *
     * @return string HTML form pegawai
     *
     * @throws PageNotFoundException bila pegawai tidak ditemukan
     */
    public function edit(int $id): string
    {
        $employee = Services::employeeService()->find($id);

        if ($employee === null) {
            throw PageNotFoundException::forPageNotFound('Pegawai tidak ditemukan.');
        }

        return $this->renderForm($employee);
    }

    /**
     * Menyimpan perubahan pegawai setelah validasi server.
     *
     * @param int $id ID pegawai
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     *
     * @throws PageNotFoundException bila pegawai tidak ditemukan
     */
    public function update(int $id): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()
                ->to(site_url('employees/' . $id . '/edit'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $result = Services::employeeService()->update(
            $id,
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === EmployeeSaveResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Pegawai tidak ditemukan.');
        }

        if ($result === EmployeeSaveResult::Saved) {
            return redirect()
                ->to(site_url('employees'))
                ->with('success', 'Data pegawai berhasil diperbarui.');
        }

        return redirect()
            ->to(site_url('employees/' . $id . '/edit'))
            ->withInput()
            ->with('error', $this->saveErrorMessage($result));
    }

    /**
     * Menonaktifkan pegawai tanpa menghapus data historisnya.
     *
     * Aturan bisnis: FR-MD-2 (pegawai dinonaktifkan, bukan dihapus).
     *
     * @param int $id ID pegawai
     *
     * @return RedirectResponse pengalihan kembali ke daftar pegawai
     *
     * @throws PageNotFoundException bila pegawai tidak ditemukan
     */
    public function deactivate(int $id): RedirectResponse
    {
        return $this->changeStatus($id, false, 'Pegawai dinonaktifkan.');
    }

    /**
     * Mengaktifkan kembali pegawai yang sebelumnya nonaktif.
     *
     * @param int $id ID pegawai
     *
     * @return RedirectResponse pengalihan kembali ke daftar pegawai
     *
     * @throws PageNotFoundException bila pegawai tidak ditemukan
     */
    public function activate(int $id): RedirectResponse
    {
        return $this->changeStatus($id, true, 'Pegawai diaktifkan kembali.');
    }

    /**
     * Menampilkan form unggah berkas CSV pegawai.
     *
     * @return string HTML halaman impor pegawai
     */
    public function importForm(): string
    {
        return view('employees/import');
    }

    /**
     * Mengimpor pegawai dari berkas CSV yang diunggah.
     *
     * Berkas dibaca di memori dan tidak disimpan ke filesystem. Baris tidak
     * valid dilaporkan per baris, sedangkan baris valid tetap disimpan.
     *
     * @return RedirectResponse pengalihan kembali ke halaman impor
     */
    public function import(): RedirectResponse
    {
        $file = $this->request->getFile('csv_file');

        if (! $file instanceof UploadedFile) {
            return $this->importRedirect('Pilih berkas CSV yang akan diimpor.');
        }

        $fileError = $this->validateImportFile($file);

        if ($fileError !== null) {
            return $this->importRedirect($fileError);
        }

        $path    = $file->getTempName();
        $content = is_readable($path) ? file_get_contents($path) : false;

        if (! is_string($content)) {
            return $this->importRedirect('Berkas CSV tidak dapat dibaca.');
        }

        $result  = Services::employeeService()->import(
            $content,
            $this->now(),
            $this->auditActor(),
        );
        $message = sprintf(
            'Impor selesai: %d baris berhasil, %d baris dilewati.',
            $result->imported,
            $result->skipped,
        );

        $response = $this->importRedirect($message, 'success');

        if ($result->errors !== []) {
            return $response->with('import_errors', $result->errors);
        }

        return $response;
    }

    /**
     * Merender form tambah atau ubah pegawai.
     *
     * @param array<string, mixed>|null $employee baris pegawai, atau null untuk tambah
     *
     * @return string HTML form pegawai
     */
    private function renderForm(?array $employee): string
    {
        return view('employees/form', [
            'employee'    => $employee,
            'isEdit'      => $employee !== null,
            'departments' => Services::employeeService()->formOptions(),
        ]);
    }

    /**
     * Mengambil nilai form pegawai dari request.
     *
     * @return array<string, mixed> nilai mentah yang akan dinormalisasi service
     */
    private function formInput(): array
    {
        return [
            'employee_no'   => (string) $this->request->getPost('employee_no'),
            'pin'           => (string) $this->request->getPost('pin'),
            'nik'           => (string) $this->request->getPost('nik'),
            'name'          => (string) $this->request->getPost('name'),
            'device_name'   => (string) $this->request->getPost('device_name'),
            'department_id' => (string) $this->request->getPost('department_id'),
            'position'      => (string) $this->request->getPost('position'),
            'join_date'     => (string) $this->request->getPost('join_date'),
            'resign_date'   => (string) $this->request->getPost('resign_date'),
        ];
    }

    /**
     * Mengubah status pegawai dan menerjemahkan hasilnya menjadi flash.
     *
     * @param int    $id       ID pegawai
     * @param bool   $isActive true untuk aktif, false untuk nonaktif
     * @param string $success  pesan bila perubahan berhasil
     *
     * @return RedirectResponse pengalihan kembali ke daftar pegawai
     *
     * @throws PageNotFoundException bila pegawai tidak ditemukan
     */
    private function changeStatus(int $id, bool $isActive, string $success): RedirectResponse
    {
        $result = Services::employeeService()->setStatus(
            $id,
            $isActive,
            $this->now(),
            $this->auditActor(),
        );

        if ($result === EmployeeStatusResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Pegawai tidak ditemukan.');
        }

        return redirect()
            ->to(site_url('employees'))
            ->with('success', $success);
    }

    /**
     * Memvalidasi berkas CSV sebelum isinya diproses.
     *
     * Ekstensi, tipe MIME, ukuran, dan status unggah diperiksa. Berkas tidak
     * pernah disimpan sehingga tidak ada risiko eksekusi dari direktori publik.
     *
     * @param UploadedFile $file berkas unggahan
     *
     * @return string|null pesan kesalahan, atau null bila berkas layak diproses
     */
    private function validateImportFile(UploadedFile $file): ?string
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            return 'Berkas gagal diunggah. Silakan coba lagi.';
        }

        if (strtolower($file->getClientExtension()) !== self::IMPORT_EXTENSION) {
            return 'Berkas harus berformat CSV.';
        }

        $size = $file->getSize();

        if ($size === false || $size > self::MAX_IMPORT_BYTES) {
            return 'Ukuran berkas maksimal 2 MB.';
        }

        if (! in_array($file->getMimeType(), self::IMPORT_MIME_TYPES, true)) {
            return 'Tipe berkas tidak didukung. Unggah berkas CSV.';
        }

        return null;
    }

    /**
     * Mengalihkan ke halaman impor dengan pesan flash.
     *
     * @param string $message pesan yang ditampilkan
     * @param string $type    tipe flash: `error` atau `success`
     *
     * @return RedirectResponse pengalihan ke halaman impor
     */
    private function importRedirect(string $message, string $type = 'error'): RedirectResponse
    {
        return redirect()
            ->to(site_url('employees/import'))
            ->with($type, $message);
    }

    /**
     * Memilih status filter yang valid, atau string kosong untuk semua.
     *
     * @return string nilai status enum, atau string kosong
     */
    private function selectedStatus(): string
    {
        $status = strtolower(trim((string) $this->request->getGet('status')));

        return in_array($status, ['active', 'inactive'], true) ? $status : '';
    }

    /**
     * Menerjemahkan hasil penyimpanan menjadi pesan kesalahan.
     *
     * @param EmployeeSaveResult $result hasil penyimpanan selain Saved/NotFound
     *
     * @return string pesan untuk flash error
     */
    private function saveErrorMessage(EmployeeSaveResult $result): string
    {
        return match ($result) {
            EmployeeSaveResult::DuplicateEmployeeNo => 'Nomor pegawai sudah digunakan.',
            EmployeeSaveResult::DuplicatePin        => 'PIN sudah digunakan.',
            EmployeeSaveResult::InvalidDepartment   => 'Departemen yang dipilih tidak ditemukan.',
            EmployeeSaveResult::InvalidDate         => 'Tanggal harus berformat YYYY-MM-DD dan valid.',
            EmployeeSaveResult::InvalidData         => 'Data pegawai tidak valid. Periksa kembali isian wajib.',
            default                                 => 'Pegawai gagal disimpan.',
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
