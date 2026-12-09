<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\Device\PinMappingResult;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Menghubungkan PIN mesin yang belum terdaftar ke pegawai.
 *
 * Layer: Controller. Halaman daftar PIN dan aksi pemetaan hanya meneruskan
 * input tervalidasi ke `PinMappingService`; pengisian log lama dan antrian
 * kalkulasi berada di service.
 *
 * Aturan bisnis: docs/TASKS.md T-008 dan docs/UI_REPORTS.md A7.2.
 */
final class PinMappingController extends BaseController
{
    /**
     * Menampilkan daftar PIN yang belum terpetakan ke pegawai.
     *
     * @return string HTML halaman pemetaan PIN
     */
    public function index(): string
    {
        $search  = trim((string) $this->request->getGet('q'));
        $page    = max(1, (int) $this->request->getGet('page'));
        $perPage = (int) config(Pager::class)->perPage;
        $service = Services::pinMappingService();
        $result  = $service->listUnmappedPins($search, $page, $perPage);

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('pins/index', [
            'items'     => $result['items'],
            'total'     => $result['total'],
            'search'    => $search,
            'employees' => $service->employees(),
            'pager'     => $pager,
        ]);
    }

    /**
     * Memetakan seluruh log lama satu PIN ke pegawai yang dipilih.
     *
     * @return RedirectResponse pengalihan kembali ke halaman pemetaan PIN
     */
    public function map(): RedirectResponse
    {
        $rules = [
            'pin'         => 'required|max_length[20]|regex_match[/^[A-Za-z0-9_-]{1,20}$/]',
            'employee_id' => 'required|is_natural_no_zero',
        ];

        if (! $this->validate($rules)) {
            return redirect()
                ->to(site_url('devices/unmapped-pins'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $pin    = trim((string) $this->request->getPost('pin'));
        $result = Services::pinMappingService()->map(
            $pin,
            (int) $this->request->getPost('employee_id'),
            $this->now(),
        );

        if ($result === PinMappingResult::Mapped) {
            return redirect()
                ->to(site_url('devices/unmapped-pins'))
                ->with('success', 'PIN ' . $pin . ' berhasil dihubungkan. Log lama diperbarui dan dimasukkan ke antrian kalkulasi.');
        }

        $message = match ($result) {
            PinMappingResult::EmployeeNotFound => 'Pegawai yang dipilih tidak ditemukan.',
            PinMappingResult::PinNotFound      => 'PIN tidak ditemukan atau seluruh lognya sudah dipetakan.',
        };

        return redirect()
            ->to(site_url('devices/unmapped-pins'))
            ->with('error', $message);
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
