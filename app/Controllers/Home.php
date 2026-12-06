<?php

declare(strict_types=1);

namespace App\Controllers;

use Config\Services;

/**
 * Menampilkan halaman awal setelah pengguna berhasil login.
 *
 * Halaman ini sementara hanya menampilkan identitas pengguna dan tombol keluar.
 * Layout dan dashboard lengkap dibangun pada T-004.
 */
final class Home extends BaseController
{
    /**
     * Menampilkan halaman dashboard sementara.
     *
     * @return string HTML halaman awal
     */
    public function index(): string
    {
        return view('home', [
            'user' => Services::auth()->currentUser(),
        ]);
    }
}
