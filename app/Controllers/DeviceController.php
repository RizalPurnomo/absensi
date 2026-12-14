<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\Device\CommandQueueResult;
use App\Domain\Device\DeviceStatus;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Menampilkan dan mengelola mesin absensi dari sisi admin.
 *
 * Layer: Controller. Halaman daftar, detail, aktivasi, penonaktifan, serta
 * antrian perintah hanya meneruskan input tervalidasi ke `DeviceService`.
 * Seluruh aturan status device dan format perintah berada di service.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.1 dan §7.3, docs/TASKS.md T-007.
 */
final class DeviceController extends BaseController
{
    /**
     * Menampilkan daftar device dengan filter pencarian dan status.
     *
     * @return string HTML halaman daftar device
     */
    public function index(): string
    {
        $search  = trim((string) $this->request->getGet('q'));
        $status  = $this->selectedStatus();
        $page    = max(1, (int) $this->request->getGet('page'));
        $perPage = (int) config(Pager::class)->perPage;
        $result  = Services::deviceService()->listDevices($search, $status, $page, $perPage, $this->now());

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('devices/index', [
            'items'  => $result['items'],
            'total'  => $result['total'],
            'search' => $search,
            'status' => $status,
            'pager'  => $pager,
        ]);
    }

    /**
     * Menampilkan detail satu device beserta request dan perintah terakhir.
     *
     * @param int $id ID device
     *
     * @return string HTML halaman detail device
     *
     * @throws PageNotFoundException bila device tidak ditemukan
     */
    public function show(int $id): string
    {
        $detail = Services::deviceService()->detail($id, $this->now());

        if ($detail === null) {
            throw PageNotFoundException::forPageNotFound('Device tidak ditemukan.');
        }

        return view('devices/show', [
            'device'   => $detail['device'],
            'requests' => $detail['requests'],
            'commands' => $detail['commands'],
        ]);
    }

    /**
     * Mengaktifkan device dan meng-enqueue log yang belum diproses.
     *
     * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.5 butir 6.
     *
     * @param int $id ID device
     *
     * @return RedirectResponse pengalihan kembali ke detail device
     *
     * @throws PageNotFoundException bila device tidak ditemukan
     */
    public function activate(int $id): RedirectResponse
    {
        if (! Services::deviceService()->activate($id, $this->now())) {
            throw PageNotFoundException::forPageNotFound('Device tidak ditemukan.');
        }

        return $this->backToDetail($id, 'success', 'Device diaktifkan; log yang belum diproses masuk antrian kalkulasi dan permintaan daftar pegawai mesin diantrikan.');
    }

    /**
     * Menonaktifkan device tanpa menghapus data historisnya.
     *
     * @param int $id ID device
     *
     * @return RedirectResponse pengalihan kembali ke detail device
     *
     * @throws PageNotFoundException bila device tidak ditemukan
     */
    public function deactivate(int $id): RedirectResponse
    {
        if (! Services::deviceService()->deactivate($id, $this->now())) {
            throw PageNotFoundException::forPageNotFound('Device tidak ditemukan.');
        }

        return $this->backToDetail($id, 'success', 'Device dinonaktifkan. Data yang dikirim mesin tidak akan disimpan.');
    }

    /**
     * Mengantrikan perintah reboot untuk device aktif.
     *
     * @param int $id ID device
     *
     * @return RedirectResponse pengalihan kembali ke detail device
     *
     * @throws PageNotFoundException bila device tidak ditemukan
     */
    public function reboot(int $id): RedirectResponse
    {
        $result = Services::deviceService()->queueReboot($id, $this->now());

        return $this->commandResponse($id, $result, 'Perintah reboot ditambahkan ke antrian.');
    }

    /**
     * Mengantrikan perintah tarik ulang log ATTLOG untuk rentang tanggal.
     *
     * @param int $id ID device
     *
     * @return RedirectResponse pengalihan kembali ke detail device
     *
     * @throws PageNotFoundException bila device tidak ditemukan
     */
    public function pullLogs(int $id): RedirectResponse
    {
        $rules = [
            'start_date' => 'required|valid_date[Y-m-d]',
            'end_date'   => 'required|valid_date[Y-m-d]',
        ];

        if (! $this->validate($rules)) {
            return redirect()
                ->to(site_url('devices/' . $id))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $result = Services::deviceService()->queueLogPull(
            $id,
            (string) $this->request->getPost('start_date'),
            (string) $this->request->getPost('end_date'),
            $this->now(),
        );

        return $this->commandResponse($id, $result, 'Perintah tarik ulang log ditambahkan ke antrian.');
    }

    /**
     * Mengantrikan perintah agar mesin mengirim ulang daftar penggunanya.
     *
     * Perintah hanya dibuat untuk device aktif; bila perintah serupa masih
     * menunggu, admin mendapat pesan informasi tanpa menambah antrian baru.
     *
     * @param int $id ID device
     *
     * @return RedirectResponse pengalihan kembali ke detail device
     *
     * @throws PageNotFoundException bila device tidak ditemukan
     */
    public function pullUsers(int $id): RedirectResponse
    {
        $result = Services::deviceService()->queueUserPull($id, $this->now());

        return $this->commandResponse($id, $result, 'Perintah tarik daftar pegawai ditambahkan ke antrian.');
    }

    /**
     * Memilih status filter yang valid, atau string kosong untuk semua.
     *
     * @return string nilai status enum, atau string kosong
     */
    private function selectedStatus(): string
    {
        $status = strtolower(trim((string) $this->request->getGet('status')));

        return DeviceStatus::tryFrom($status) instanceof DeviceStatus ? $status : '';
    }

    /**
     * Menerjemahkan hasil antrian perintah menjadi pesan flash.
     *
     * @param int                $deviceId ID device tujuan
     * @param CommandQueueResult $result   hasil penambahan perintah
     * @param string             $success  pesan bila perintah berhasil diantrikan
     *
     * @return RedirectResponse pengalihan kembali ke detail device
     *
     * @throws PageNotFoundException bila device tidak ditemukan
     */
    private function commandResponse(int $deviceId, CommandQueueResult $result, string $success): RedirectResponse
    {
        if ($result === CommandQueueResult::DeviceNotFound) {
            throw PageNotFoundException::forPageNotFound('Device tidak ditemukan.');
        }

        if ($result === CommandQueueResult::DeviceNotActive) {
            return $this->backToDetail($deviceId, 'error', 'Perintah hanya dapat diantrikan untuk device aktif.');
        }

        if ($result === CommandQueueResult::InvalidDateRange) {
            return $this->backToDetail($deviceId, 'error', 'Rentang tanggal tidak valid. Tanggal akhir tidak boleh sebelum tanggal awal.');
        }

        if ($result === CommandQueueResult::AlreadyQueued) {
            return $this->backToDetail($deviceId, 'info', 'Perintah serupa masih menunggu di antrian; tidak ada perintah baru yang ditambahkan.');
        }

        return $this->backToDetail($deviceId, 'success', $success);
    }

    /**
     * Mengalihkan ke halaman detail device dengan pesan flash.
     *
     * @param int    $deviceId ID device tujuan
     * @param string $type     tipe flash: `success`, `info`, atau `error`
     * @param string $message  pesan yang ditampilkan
     *
     * @return RedirectResponse pengalihan ke detail device
     */
    private function backToDetail(int $deviceId, string $type, string $message): RedirectResponse
    {
        return redirect()->to(site_url('devices/' . $deviceId))->with($type, $message);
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
