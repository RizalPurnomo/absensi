<?php

declare(strict_types=1);

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

/**
 * Membatasi akses route berdasarkan role pengguna yang sudah login.
 *
 * Role yang diizinkan diberikan sebagai argumen filter pada route, misalnya
 * `role:admin,hr`. Filter menolak akses dengan HTTP 403 bila role tidak ada
 * dalam daftar, sehingga pembatasan tidak hanya bergantung pada tampilan menu.
 *
 * Aturan bisnis: docs/PRD.md §2.3 dan docs/UI_REPORTS.md §7.1.
 */
final class RoleFilter implements FilterInterface
{
    /**
     * Memeriksa role pengguna terhadap daftar role yang diizinkan route.
     *
     * @param RequestInterface  $request   request yang sedang diproses
     * @param list<string>|null $arguments daftar role yang diizinkan route
     *
     * @return ResponseInterface|null respons 403/pengalihan, atau null bila akses diizinkan
     *
     * Contoh: route `role:admin,hr` dan pengguna `supervisor` => HTTP 403.
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        $user = Services::auth()->currentUser();

        if ($user === null) {
            return redirect()->to(site_url('login'))->with('error', 'Silakan masuk terlebih dahulu.');
        }

        $allowedRoles = is_array($arguments) ? $arguments : [];

        if ($allowedRoles === [] || ! in_array((string) ($user['role'] ?? ''), $allowedRoles, true)) {
            return $this->forbiddenResponse();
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
     * Membuat respons HTTP 403 untuk role yang tidak berhak.
     *
     * @return ResponseInterface respons dengan status 403
     */
    private function forbiddenResponse(): ResponseInterface
    {
        return service('response')
            ->setStatusCode(403, 'Forbidden')
            ->setBody(view('errors/html/error_403'));
    }
}
