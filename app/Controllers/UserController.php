<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\Auth\Role;
use App\Domain\Auth\UserSaveResult;
use App\Services\UserService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Mengelola akun pengguna dari halaman admin.
 *
 * Layer: Controller. Validasi sintaks form dan pemilihan pesan dilakukan di
 * sini; aturan username, peran, departemen, dan password berada di UserService.
 *
 * Aturan bisnis: docs/PRD.md §2.3 dan docs/UI_REPORTS.md §7.1–§7.2.
 */
final class UserController extends BaseController
{
    /** Aturan validasi umum form akun. */
    private const RULES = [
        'username'      => 'required|max_length[100]|regex_match[/^[A-Za-z0-9_.-]+$/]',
        'name'          => 'required|max_length[100]',
        'role'          => 'required|in_list[admin,hr,supervisor]',
        'department_id' => 'permit_empty|is_natural_no_zero',
    ];

    /**
     * Menampilkan daftar akun dengan pencarian dan paginasi.
     *
     * @return string HTML halaman daftar pengguna
     */
    public function index(): string
    {
        $search  = trim((string) $this->request->getGet('q'));
        $page    = max(1, (int) $this->request->getGet('page'));
        $perPage = (int) config(Pager::class)->perPage;
        $result  = Services::userService()->list($search, $page, $perPage);

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('users/index', [
            'items'  => $result['items'],
            'total'  => $result['total'],
            'search' => $search,
            'pager'  => $pager,
        ]);
    }

    /**
     * Menampilkan form akun baru.
     *
     * @return string HTML form pengguna
     */
    public function new(): string
    {
        return $this->renderForm(null);
    }

    /**
     * Menyimpan akun baru setelah validasi server.
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     */
    public function create(): RedirectResponse
    {
        if (! $this->validate(self::RULES + $this->passwordRules(true))) {
            return $this->backWithInput('users/new');
        }

        $result = Services::userService()->create(
            $this->formInput(),
            (string) $this->request->getPost('password'),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === UserSaveResult::Saved) {
            return redirect()->to(site_url('users'))->with('success', 'Pengguna berhasil ditambahkan.');
        }

        return $this->backWithInput('users/new', $this->saveErrorMessage($result));
    }

    /**
     * Menampilkan form perubahan akun.
     *
     * @param int $id ID akun
     *
     * @return string HTML form pengguna
     *
     * @throws PageNotFoundException bila akun tidak ditemukan
     */
    public function edit(int $id): string
    {
        $user = Services::userService()->find($id);

        if ($user === null) {
            throw PageNotFoundException::forPageNotFound('Pengguna tidak ditemukan.');
        }

        return $this->renderForm($user);
    }

    /**
     * Menyimpan perubahan akun setelah validasi server.
     *
     * @param int $id ID akun
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     *
     * @throws PageNotFoundException bila akun tidak ditemukan
     */
    public function update(int $id): RedirectResponse
    {
        if (! $this->validate(self::RULES + $this->passwordRules(false))) {
            return $this->backWithInput('users/' . $id . '/edit');
        }

        $result = Services::userService()->update(
            $id,
            $this->formInput(),
            (string) $this->request->getPost('password'),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === UserSaveResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Pengguna tidak ditemukan.');
        }

        if ($result === UserSaveResult::Saved) {
            return redirect()->to(site_url('users'))->with('success', 'Pengguna berhasil diperbarui.');
        }

        return $this->backWithInput('users/' . $id . '/edit', $this->saveErrorMessage($result));
    }

    /**
     * Menonaktifkan akun tanpa menghapus baris.
     *
     * @param int $id ID akun
     *
     * @return RedirectResponse pengalihan kembali ke daftar pengguna
     *
     * @throws PageNotFoundException bila akun tidak ditemukan
     */
    public function deactivate(int $id): RedirectResponse
    {
        return $this->changeActive($id, false, 'Pengguna berhasil dinonaktifkan.');
    }

    /**
     * Mengaktifkan kembali akun.
     *
     * @param int $id ID akun
     *
     * @return RedirectResponse pengalihan kembali ke daftar pengguna
     *
     * @throws PageNotFoundException bila akun tidak ditemukan
     */
    public function activate(int $id): RedirectResponse
    {
        return $this->changeActive($id, true, 'Pengguna berhasil diaktifkan.');
    }

    /**
     * Mengubah status aktif akun dan menerjemahkan hasilnya.
     *
     * @param int    $id      ID akun
     * @param bool   $isActive status baru
     * @param string $success pesan sukses untuk flash message
     *
     * @return RedirectResponse pengalihan kembali ke daftar pengguna
     *
     * @throws PageNotFoundException bila akun tidak ditemukan
     */
    private function changeActive(int $id, bool $isActive, string $success): RedirectResponse
    {
        $result = Services::userService()->setActive($id, $isActive, $this->now(), $this->auditActor());

        if ($result === UserSaveResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Pengguna tidak ditemukan.');
        }

        if ($result === UserSaveResult::CannotModifySelf) {
            return redirect()->to(site_url('users'))->with('error', 'Akun sendiri tidak dapat dinonaktifkan.');
        }

        return redirect()->to(site_url('users'))->with('success', $success);
    }

    /**
     * Merender form tambah atau ubah akun.
     *
     * @param array<string, mixed>|null $user baris akun, atau null untuk tambah
     *
     * @return string HTML form pengguna
     */
    private function renderForm(?array $user): string
    {
        return view('users/form', [
            'user'        => $user,
            'isEdit'      => $user !== null,
            'departments' => Services::userService()->departmentOptions(),
            'roles'       => array_map(
                static fn (Role $role): array => ['value' => $role->value, 'label' => $role->label()],
                Role::cases(),
            ),
        ]);
    }

    /**
     * Mengambil nilai form akun dari request tanpa password.
     *
     * @return array<string, mixed> nilai mentah yang akan dinormalisasi service
     */
    private function formInput(): array
    {
        return [
            'username'      => (string) $this->request->getPost('username'),
            'name'          => (string) $this->request->getPost('name'),
            'role'          => (string) $this->request->getPost('role'),
            'department_id' => (string) $this->request->getPost('department_id'),
        ];
    }

    /**
     * Menyusun aturan validasi password untuk tambah atau ubah akun.
     *
     * @param bool $isCreate true saat membuat akun baru
     *
     * @return array<string, string> aturan password dan konfirmasinya
     */
    private function passwordRules(bool $isCreate): array
    {
        $min = UserService::MIN_PASSWORD_LENGTH;

        return $isCreate
            ? [
                'password'         => 'required|min_length[' . $min . ']',
                'confirm_password' => 'required|matches[password]',
            ]
            : [
                'password'         => 'permit_empty|min_length[' . $min . ']',
                'confirm_password' => 'permit_empty|matches[password]',
            ];
    }

    /**
     * Kembali ke form dengan input lama yang sudah dibersihkan dari password.
     *
     * @param string      $path    tujuan pengalihan
     * @param string|null $message pesan error tambahan, atau null bila hanya error validasi
     *
     * @return RedirectResponse pengalihan ke form
     */
    private function backWithInput(string $path, ?string $message = null): RedirectResponse
    {
        $post = $this->request->getPost() ?? [];
        unset($post['password'], $post['confirm_password'], $post['csrf_test_name']);

        Services::session()->setFlashdata('_ci_old_input', ['get' => [], 'post' => $post]);

        $response = redirect()->to(site_url($path))->with('errors', $this->validator->getErrors());

        return $message === null ? $response : $response->with('error', $message);
    }

    /**
     * Menerjemahkan hasil penyimpanan menjadi pesan kesalahan.
     *
     * @param UserSaveResult $result hasil penyimpanan selain Saved/NotFound
     *
     * @return string pesan untuk flash error
     */
    private function saveErrorMessage(UserSaveResult $result): string
    {
        return match ($result) {
            UserSaveResult::DuplicateUsername  => 'Username sudah digunakan akun lain.',
            UserSaveResult::InvalidDepartment  => 'Departemen untuk supervisor wajib dipilih dan harus valid.',
            UserSaveResult::InvalidRole        => 'Peran yang dipilih tidak dikenal.',
            UserSaveResult::CannotModifySelf   => 'Peran atau status akun sendiri tidak dapat diubah.',
            UserSaveResult::InvalidInput       => 'Username, nama, dan password wajib diisi dengan benar.',
            default                            => 'Pengguna gagal disimpan.',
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
