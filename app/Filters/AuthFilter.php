<?php

declare(strict_types=1);

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

/**
 * Membatasi akses halaman web hanya untuk pengguna yang sudah login.
 *
 * Filter ini juga memaksa pengguna dengan `must_change_password = 1` untuk
 * mengganti password lebih dahulu, kecuali saat membuka halaman ganti password
 * atau keluar aplikasi.
 *
 * Aturan bisnis: docs/TASKS.md T-003 (akses tanpa login diarahkan ke login).
 */
final class AuthFilter implements FilterInterface
{
    /**
     * Path yang tetap boleh diakses saat pengguna wajib mengganti password.
     *
     * @var list<string>
     */
    private const PASSWORD_CHANGE_ALLOWED_PATHS = ['change-password', 'logout'];

    /**
     * Mengarahkan pengguna yang belum login atau wajib ganti password.
     *
     * @param RequestInterface  $request   request yang sedang diproses
     * @param list<string>|null $arguments argumen filter (tidak dipakai)
     *
     * @return ResponseInterface|null respons pengalihan, atau null bila akses diizinkan
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        $auth = Services::auth();

        if (! $auth->isAuthenticated()) {
            return redirect()->to(site_url('login'))->with('error', 'Silakan masuk terlebih dahulu.');
        }

        if ($auth->mustChangePassword() && ! $this->isPasswordChangeRequest($request)) {
            return redirect()
                ->to(site_url('change-password'))
                ->with('error', 'Anda wajib mengganti password terlebih dahulu.');
        }

        return null;
    }

    /**
     * Tidak ada tindakan setelah request selesai.
     *
     * @param RequestInterface  $request   request yang sedang diproses
     * @param ResponseInterface $response  respons yang dihasilkan
     * @param list<string>|null $arguments argumen filter (tidak dipakai)
     *
     * @return ResponseInterface|null selalu null
     */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }

    /**
     * Menentukan apakah request menuju halaman yang dikecualikan dari paksaan ganti password.
     *
     * @param RequestInterface $request request yang sedang diproses
     *
     * @return bool true bila request boleh dilanjutkan tanpa mengganti password
     */
    private function isPasswordChangeRequest(RequestInterface $request): bool
    {
        if (! $request instanceof IncomingRequest) {
            return false;
        }

        $path = trim($request->getPath(), '/');

        return in_array($path, self::PASSWORD_CHANGE_ALLOWED_PATHS, true);
    }
}
