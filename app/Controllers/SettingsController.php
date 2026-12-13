<?php

declare(strict_types=1);

namespace App\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Menampilkan dan menyimpan pengaturan aplikasi dari halaman admin.
 *
 * Layer: Controller. Form dan validasi sintaks hanya meneruskan input ke
 * `SettingsService`; aturan nilai yang sah, penulisan, dan audit berada di
 * service/domain.
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6 dan docs/UI_REPORTS.md bagian 7.1.
 */
final class SettingsController extends BaseController
{
    /**
     * Menampilkan seluruh pengaturan beserta nilai saat ini.
     *
     * @return string HTML halaman pengaturan
     */
    public function index(): string
    {
        return view('settings/index', [
            'items' => Services::settingsService()->items(),
        ]);
    }

    /**
     * Menyimpan perubahan pengaturan setelah validasi server.
     *
     * @return RedirectResponse pengalihan kembali ke halaman pengaturan
     */
    public function update(): RedirectResponse
    {
        $service = Services::settingsService();

        if (! $this->validate($service->rules())) {
            return redirect()
                ->to(site_url('settings'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $service->update($this->formInput(), $this->now(), $this->auditActor());

        return redirect()
            ->to(site_url('settings'))
            ->with('success', 'Pengaturan berhasil disimpan. Perubahan berlaku pada perhitungan ulang berikutnya.');
    }

    /**
     * Mengambil nilai seluruh pengaturan yang dikenal dari request.
     *
     * @return array<string, string> nilai mentah per nama pengaturan
     */
    private function formInput(): array
    {
        $input = [];

        foreach (array_keys(Services::settingsService()->rules()) as $key) {
            $input[$key] = (string) $this->request->getPost($key);
        }

        return $input;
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
