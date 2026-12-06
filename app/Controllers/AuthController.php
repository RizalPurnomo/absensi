<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\Auth\LoginOutcome;
use CodeIgniter\HTTP\RedirectResponse;
use Config\Services;
use DateTimeImmutable;

/**
 * Menangani login, logout, dan kewajiban ganti password.
 *
 * Controller ini tipis: validasi input dan orkestrasi panggilan ke
 * `AuthService`. Aturan autentikasi, pembatasan percobaan, dan pembaruan sesi
 * berada di Service.
 *
 * Aturan bisnis: docs/TASKS.md T-003.
 */
final class AuthController extends BaseController
{
    /**
     * Menampilkan form login.
     *
     * Jika pengguna sudah login, diarahkan ke dashboard atau halaman ganti
     * password sesuai status akunnya.
     *
     * @return string|RedirectResponse halaman login atau pengalihan
     */
    public function showLogin(): string|RedirectResponse
    {
        $auth = Services::auth();

        if ($auth->isAuthenticated()) {
            return redirect()->to(site_url($auth->mustChangePassword() ? 'change-password' : '/'));
        }

        return view('auth/login');
    }

    /**
     * Memproses percobaan login dari form.
     *
     * @return RedirectResponse pengalihan ke dashboard, ganti password, atau login
     */
    public function login(): RedirectResponse
    {
        $rules = [
            'username' => 'required',
            'password' => 'required',
        ];

        if (! $this->validate($rules)) {
            return redirect()->to(site_url('login'))->withInput()->with('error', 'Username dan password wajib diisi.');
        }

        $result = Services::auth()->attempt(
            (string) $this->request->getPost('username'),
            (string) $this->request->getPost('password'),
            $this->request->getIPAddress(),
            new DateTimeImmutable(),
        );

        return match ($result->outcome) {
            LoginOutcome::Success => redirect()->to(site_url(
                $result->user !== null && (bool) ($result->user['must_change_password'] ?? false)
                    ? 'change-password'
                    : '/',
            )),
            LoginOutcome::Throttled => redirect()->to(site_url('login'))->withInput()->with(
                'error',
                'Terlalu banyak percobaan gagal. Coba lagi dalam 15 menit.',
            ),
            LoginOutcome::InvalidCredentials => redirect()->to(site_url('login'))->withInput()->with(
                'error',
                'Username atau password salah.',
            ),
        };
    }

    /**
     * Mengakhiri sesi pengguna yang sedang login.
     *
     * @return RedirectResponse pengalihan ke halaman login
     */
    public function logout(): RedirectResponse
    {
        Services::auth()->logout();

        return redirect()->to(site_url('login'))->with('success', 'Anda telah keluar.');
    }

    /**
     * Menampilkan form ganti password.
     *
     * Hanya bisa diakses setelah login karena diproteksi AuthFilter.
     *
     * @return string HTML form ganti password
     */
    public function showChangePassword(): string
    {
        return view('auth/change_password', [
            'mustChangePassword' => Services::auth()->mustChangePassword(),
        ]);
    }

    /**
     * Memproses penggantian password pengguna yang sedang login.
     *
     * @return RedirectResponse pengalihan ke dashboard atau kembali ke form
     */
    public function changePassword(): RedirectResponse
    {
        $rules = [
            'current_password' => 'required',
            'new_password'     => 'required|min_length[8]',
            'confirm_password' => 'required|matches[new_password]',
        ];

        if (! $this->validate($rules, [
            'new_password' => [
                'min_length' => 'Password baru minimal 8 karakter.',
            ],
            'confirm_password' => [
                'matches' => 'Konfirmasi password tidak sama.',
            ],
        ])) {
            $errors = $this->validator?->getErrors() ?? [];
            $message = reset($errors);
            $message = is_string($message) && $message !== '' ? $message : 'Data ganti password tidak valid.';

            return redirect()->to(site_url('change-password'))->with('error', $message);
        }

        $user = Services::auth()->currentUser();
        $userId = is_array($user) ? (int) ($user['id'] ?? 0) : 0;

        $changed = Services::auth()->changePassword(
            $userId,
            (string) $this->request->getPost('current_password'),
            (string) $this->request->getPost('new_password'),
        );

        if (! $changed) {
            return redirect()->to(site_url('change-password'))->with('error', 'Password lama tidak sesuai.');
        }

        return redirect()->to(site_url('/'))->with('success', 'Password berhasil diperbarui.');
    }
}
