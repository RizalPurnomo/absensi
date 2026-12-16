<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\Device\DeviceUserCreateResult;
use App\Domain\Device\DeviceUserLinkResult;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Mengelola daftar pengguna mesin absensi dan pemetaannya ke pegawai.
 *
 * Layer: Controller. Daftar, form pembuatan pegawai, dan aksi pemetaan hanya
 * meneruskan input tervalidasi ke `DeviceUserService`; aturan pemetaan PIN,
 * pengisian log lama, dan antrian kalkulasi berada di service.
 *
 * Aturan bisnis: docs/TASKS.md T-033/T-034, docs/UI_REPORTS.md §7.3, dan
 * docs/ADMS_PROTOCOL.md §5.3.
 */
final class DeviceUserController extends BaseController
{
    /** Aturan validasi form pegawai baru dari data mesin. */
    private const CREATE_RULES = [
        'employee_no'   => 'required|max_length[30]',
        'name'          => 'required|max_length[150]',
        'department_id' => 'required|is_natural_no_zero',
        'position'      => 'permit_empty|max_length[100]',
        'join_date'     => 'permit_empty|valid_date[Y-m-d]',
    ];

    /**
     * Menampilkan daftar pengguna mesin dengan filter mesin, status, dan pencarian.
     *
     * @return string HTML halaman Pegawai Mesin
     */
    public function index(): string
    {
        $search   = trim((string) $this->request->getGet('q'));
        $deviceId = max(0, (int) $this->request->getGet('device_id'));
        $mapping  = $this->selectedMapping();
        $page     = max(1, (int) $this->request->getGet('page'));
        $perPage  = (int) config(Pager::class)->perPage;
        $service  = Services::deviceUserService();
        $result   = $service->list($search, $deviceId, $mapping, $page, $perPage);

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('devices/users', [
            'items'          => $result['items'],
            'total'          => $result['total'],
            'search'         => $search,
            'deviceId'       => $deviceId,
            'mapping'        => $mapping,
            'devices'        => $service->devices(),
            'employees'      => $service->employees(),
            'hasDepartments' => Services::employeeService()->formOptions() !== [],
            'pager'          => $pager,
        ]);
    }

    /**
     * Menampilkan form pembuatan pegawai dari satu baris pengguna mesin.
     *
     * @param int $id ID baris `device_users`
     *
     * @return string|RedirectResponse HTML form atau pengalihan bila sudah terhubung
     *
     * @throws PageNotFoundException bila baris pengguna mesin tidak ditemukan
     */
    public function createEmployeeForm(int $id): string|RedirectResponse
    {
        $user = Services::deviceUserService()->find($id);

        if ($user === null) {
            throw PageNotFoundException::forPageNotFound('Pengguna mesin tidak ditemukan.');
        }

        if ($user['employee_id'] !== null) {
            return redirect()
                ->to(site_url('devices/users'))
                ->with('info', 'PIN ' . (string) $user['pin'] . ' sudah terhubung ke pegawai.');
        }

        $departments = Services::employeeService()->formOptions();

        if ($departments === []) {
            return redirect()
                ->to(site_url('devices/users'))
                ->with('error', 'Belum ada departemen; tambahkan departemen sebelum membuat pegawai.');
        }

        return view('devices/users_form', [
            'user'        => $user,
            'departments' => $departments,
        ]);
    }

    /**
     * Membuat pegawai baru dari baris pengguna mesin lalu menghubungkannya.
     *
     * PIN diambil dari baris mesin oleh service sehingga form tidak menerima
     * PIN dari pengguna. Bila validasi gagal, isian dikembalikan ke form.
     *
     * @param int $id ID baris `device_users`
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     *
     * @throws PageNotFoundException bila baris pengguna mesin tidak ditemukan
     */
    public function createEmployee(int $id): RedirectResponse
    {
        if (! $this->validate(self::CREATE_RULES)) {
            return redirect()
                ->to(site_url('devices/users/' . $id . '/create-employee'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $result = Services::deviceUserService()->createEmployeeForUser(
            $id,
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === DeviceUserCreateResult::UserNotFound) {
            throw PageNotFoundException::forPageNotFound('Pengguna mesin tidak ditemukan.');
        }

        if ($result === DeviceUserCreateResult::Created) {
            return redirect()
                ->to(site_url('devices/users'))
                ->with('success', 'Pegawai berhasil dibuat dan PIN mesin langsung dihubungkan.');
        }

        if ($result === DeviceUserCreateResult::AlreadyLinked) {
            return redirect()
                ->to(site_url('devices/users'))
                ->with('info', 'Pengguna mesin tersebut sudah terhubung ke pegawai.');
        }

        return redirect()
            ->to(site_url('devices/users/' . $id . '/create-employee'))
            ->withInput()
            ->with('error', $this->createErrorMessage($result));
    }

    /**
     * Menghubungkan satu baris pengguna mesin ke pegawai yang sudah ada.
     *
     * @param int $id ID baris `device_users`
     *
     * @return RedirectResponse pengalihan kembali ke daftar pengguna mesin
     *
     * @throws PageNotFoundException bila baris pengguna mesin tidak ditemukan
     */
    public function link(int $id): RedirectResponse
    {
        $rules = ['employee_id' => 'required|is_natural_no_zero'];

        if (! $this->validate($rules)) {
            return redirect()
                ->to(site_url('devices/users'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $result = Services::deviceUserService()->linkToEmployee(
            $id,
            (int) $this->request->getPost('employee_id'),
            $this->now(),
        );

        if ($result === DeviceUserLinkResult::UserNotFound) {
            throw PageNotFoundException::forPageNotFound('Pengguna mesin tidak ditemukan.');
        }

        if ($result === DeviceUserLinkResult::EmployeeNotFound) {
            return redirect()
                ->to(site_url('devices/users'))
                ->with('error', 'Pegawai yang dipilih tidak ditemukan.');
        }

        if ($result === DeviceUserLinkResult::AlreadyLinked) {
            return redirect()
                ->to(site_url('devices/users'))
                ->with('info', 'Pengguna mesin tersebut sudah terhubung ke pegawai.');
        }

        return redirect()
            ->to(site_url('devices/users'))
            ->with('success', 'PIN mesin berhasil dihubungkan ke pegawai.');
    }

    /**
     * Mengantrikan update nama untuk satu pengguna mesin.
     *
     * @param int $id ID baris `device_users`
     *
     * @return RedirectResponse pengalihan kembali ke daftar pengguna mesin
     *
     * @throws PageNotFoundException bila baris pengguna mesin tidak ditemukan
     */
    public function pushName(int $id): RedirectResponse
    {
        $user = Services::deviceUserService()->find($id);

        if ($user === null) {
            throw PageNotFoundException::forPageNotFound('Pengguna mesin tidak ditemukan.');
        }

        $queued = Services::employeeNameSyncService()->queueForUser($id, $this->now());

        if (! $queued) {
            return redirect()
                ->to(site_url('devices/users'))
                ->with('info', 'PIN belum terhubung ke pegawai atau mesin tidak aktif.');
        }

        return redirect()
            ->to(site_url('devices/users'))
            ->with('success', 'Perintah update nama berhasil diantrikan.');
    }

    /**
     * Mengantrikan update nama untuk seluruh pegawai pada mesin aktif.
     *
     * @return RedirectResponse pengalihan kembali ke daftar pengguna mesin
     */
    public function pushAll(): RedirectResponse
    {
        $result = Services::employeeNameSyncService()->queueAll($this->now());

        return redirect()
            ->to(site_url('devices/users'))
            ->with('success', 'Perintah update nama diantrikan untuk ' . $result['queued'] . ' pengguna mesin.');
    }

    /**
     * Mengambil nilai form pegawai baru dari request.
     *
     * @return array<string, mixed> nilai mentah yang dinormalisasi service
     */
    private function formInput(): array
    {
        return [
            'employee_no'   => (string) $this->request->getPost('employee_no'),
            'name'          => (string) $this->request->getPost('name'),
            'department_id' => (string) $this->request->getPost('department_id'),
            'position'      => (string) $this->request->getPost('position'),
            'join_date'     => (string) $this->request->getPost('join_date'),
        ];
    }

    /**
     * Memilih status pemetaan filter yang valid, atau string kosong untuk semua.
     *
     * @return string `mapped`, `unmapped`, atau string kosong
     */
    private function selectedMapping(): string
    {
        $mapping = strtolower(trim((string) $this->request->getGet('status')));

        return in_array($mapping, ['mapped', 'unmapped'], true) ? $mapping : '';
    }

    /**
     * Menerjemahkan kegagalan pembuatan pegawai menjadi pesan form.
     *
     * @param DeviceUserCreateResult $result hasil selain Created/UserNotFound/AlreadyLinked
     *
     * @return string pesan untuk flash error
     */
    private function createErrorMessage(DeviceUserCreateResult $result): string
    {
        return match ($result) {
            DeviceUserCreateResult::DuplicateEmployeeNo => 'Nomor pegawai sudah digunakan.',
            DeviceUserCreateResult::DuplicatePin        => 'PIN mesin sudah dipakai pegawai lain.',
            DeviceUserCreateResult::InvalidDepartment   => 'Departemen yang dipilih tidak ditemukan.',
            DeviceUserCreateResult::InvalidDate         => 'Tanggal harus berformat YYYY-MM-DD dan valid.',
            default                                     => 'Data pegawai tidak valid. Periksa kembali isian wajib.',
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
