<?php

declare(strict_types=1);

namespace App\Controllers;

use Config\Services;

/**
 * Menampilkan halaman dashboard setelah pengguna berhasil login.
 *
 * Halaman ini memakai layout utama dan menu sesuai role. Kartu ringkasan
 * kehadiran baru diisi pada T-029.
 */
final class Home extends BaseController
{
    /**
     * Menampilkan halaman dashboard.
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
