<?php

declare(strict_types=1);

namespace App\Controllers\Master;

use App\Controllers\BaseController;
use App\Domain\Shift\ShiftDeleteResult;
use App\Domain\Shift\ShiftSaveResult;
use App\Domain\Shift\ShiftStatusResult;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Mengelola master shift kerja dari halaman admin/HR.
 *
 * Layer: Controller. Daftar, form, dan aksi status/hapus hanya meneruskan
 * input tervalidasi ke `ShiftService`; aturan jam, lintas hari, istirahat, dan
 * syarat hapus berada di service/domain.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-4 dan docs/UI_REPORTS.md bagian 7.1.
 */
final class ShiftController extends BaseController
{
    /** Aturan validasi form shift. */
    private const RULES = [
        'code'                      => 'required|max_length[20]|regex_match[/^[A-Za-z0-9_.-]+$/]',
        'name'                      => 'required|max_length[100]',
        'color'                     => 'permit_empty|max_length[7]',
        'start_time'                => 'required|regex_match[/^\d{2}:\d{2}$/]',
        'end_time'                  => 'required|regex_match[/^\d{2}:\d{2}$/]',
        'is_overnight'              => 'required|in_list[0,1]',
        'checkin_open_before_min'   => 'required|is_natural',
        'checkout_close_after_min'  => 'required|is_natural',
        'late_tolerance_min'        => 'required|is_natural',
        'early_leave_tolerance_min' => 'required|is_natural',
        'break_start'               => 'permit_empty|regex_match[/^\d{2}:\d{2}$/]',
        'break_duration_min'        => 'required|is_natural',
        'min_work_min'              => 'required|is_natural',
        'overtime_min_min'          => 'required|is_natural',
        'overtime_step_min'         => 'required|is_natural',
        'is_active'                 => 'required|in_list[0,1]',
    ];

    /**
     * Menampilkan daftar shift dengan pencarian, filter status, dan paginasi.
     *
     * @return string HTML halaman daftar shift
     */
    public function index(): string
    {
        $search  = trim((string) $this->request->getGet('q'));
        $status  = $this->selectedStatus();
        $page    = max(1, (int) $this->request->getGet('page'));
        $perPage = (int) config(Pager::class)->perPage;
        $result  = Services::shiftService()->list($search, $status, $page, $perPage);

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('shifts/index', [
            'items'  => $result['items'],
            'total'  => $result['total'],
            'search' => $search,
            'status' => $status,
            'pager'  => $pager,
        ]);
    }

    /**
     * Menampilkan form shift baru.
     *
     * @return string HTML form shift
     */
    public function new(): string
    {
        return $this->renderForm(null);
    }

    /**
     * Menyimpan shift baru setelah validasi server.
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     */
    public function create(): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return $this->backToForm('shifts/new');
        }

        $result = Services::shiftService()->create(
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result !== ShiftSaveResult::Saved) {
            return $this->backToForm('shifts/new', $this->saveErrorMessage($result));
        }

        return redirect()
            ->to(site_url('shifts'))
            ->with('success', 'Shift berhasil ditambahkan.');
    }

    /**
     * Menampilkan form perubahan shift.
     *
     * @param int $id ID shift
     *
     * @return string HTML form shift
     *
     * @throws PageNotFoundException bila shift tidak ditemukan
     */
    public function edit(int $id): string
    {
        $shift = Services::shiftService()->find($id);

        if ($shift === null) {
            throw PageNotFoundException::forPageNotFound('Shift tidak ditemukan.');
        }

        return $this->renderForm($shift);
    }

    /**
     * Menyimpan perubahan shift setelah validasi server.
     *
     * @param int $id ID shift
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     *
     * @throws PageNotFoundException bila shift tidak ditemukan
     */
    public function update(int $id): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return $this->backToForm('shifts/' . $id . '/edit');
        }

        $result = Services::shiftService()->update(
            $id,
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === ShiftSaveResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Shift tidak ditemukan.');
        }

        if ($result !== ShiftSaveResult::Saved) {
            return $this->backToForm('shifts/' . $id . '/edit', $this->saveErrorMessage($result));
        }

        return redirect()
            ->to(site_url('shifts'))
            ->with('success', 'Shift berhasil diperbarui.');
    }

    /**
     * Menonaktifkan shift tanpa menghapus histori pemakaiannya.
     *
     * @param int $id ID shift
     *
     * @return RedirectResponse pengalihan kembali ke daftar shift
     *
     * @throws PageNotFoundException bila shift tidak ditemukan
     */
    public function deactivate(int $id): RedirectResponse
    {
        return $this->changeStatus($id, false);
    }

    /**
     * Mengaktifkan kembali shift yang sebelumnya dinonaktifkan.
     *
     * @param int $id ID shift
     *
     * @return RedirectResponse pengalihan kembali ke daftar shift
     *
     * @throws PageNotFoundException bila shift tidak ditemukan
     */
    public function activate(int $id): RedirectResponse
    {
        return $this->changeStatus($id, true);
    }

    /**
     * Menghapus shift bila belum pernah dipakai.
     *
     * @param int $id ID shift
     *
     * @return RedirectResponse pengalihan kembali ke daftar shift
     *
     * @throws PageNotFoundException bila shift tidak ditemukan
     */
    public function delete(int $id): RedirectResponse
    {
        $result = Services::shiftService()->delete($id, $this->now(), $this->auditActor());

        if ($result === ShiftDeleteResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Shift tidak ditemukan.');
        }

        if ($result === ShiftDeleteResult::InUse) {
            return redirect()
                ->to(site_url('shifts'))
                ->with('error', 'Shift sudah dipakai jadwal atau kehadiran sehingga tidak dapat dihapus. Nonaktifkan shift ini sebagai gantinya.');
        }

        return redirect()
            ->to(site_url('shifts'))
            ->with('success', 'Shift berhasil dihapus.');
    }

    /**
     * Mengubah status aktif shift dan menyiapkan umpan balik.
     *
     * @param int  $id       ID shift
     * @param bool $isActive true untuk mengaktifkan
     *
     * @return RedirectResponse pengalihan kembali ke daftar shift
     *
     * @throws PageNotFoundException bila shift tidak ditemukan
     */
    private function changeStatus(int $id, bool $isActive): RedirectResponse
    {
        $result = Services::shiftService()->setStatus(
            $id,
            $isActive,
            $this->now(),
            $this->auditActor(),
        );

        if ($result === ShiftStatusResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Shift tidak ditemukan.');
        }

        if ($result === ShiftStatusResult::DefaultDayConflict) {
            return redirect()
                ->to(site_url('shifts'))
                ->with('error', 'Shift tidak dapat diaktifkan karena hari default-nya sudah dipakai shift aktif lain. Ubah hari default terlebih dahulu.');
        }

        return redirect()
            ->to(site_url('shifts'))
            ->with('success', $isActive ? 'Shift berhasil diaktifkan.' : 'Shift berhasil dinonaktifkan.');
    }

    /**
     * Merender form tambah atau ubah shift.
     *
     * @param array<string, mixed>|null $shift baris shift, atau null untuk tambah
     *
     * @return string HTML form shift
     */
    private function renderForm(?array $shift): string
    {
        return view('shifts/form', [
            'shift'  => $shift,
            'isEdit' => $shift !== null,
        ]);
    }

    /**
     * Mengambil nilai form shift dari request.
     *
     * Checkbox lintas hari dan status aktif selalu mengirim nilai `0` atau `1`
     * lewat input tersembunyi sehingga nilai lama tetap dapat dipertahankan.
     *
     * @return array<string, mixed> nilai mentah yang akan dinormalisasi service
     */
    private function formInput(): array
    {
        $defaultDays = $this->request->getPost('default_days');

        return [
            'code'                      => (string) $this->request->getPost('code'),
            'name'                      => (string) $this->request->getPost('name'),
            'color'                     => (string) $this->request->getPost('color'),
            'default_days'              => is_array($defaultDays) ? array_values($defaultDays) : [],
            'start_time'                => (string) $this->request->getPost('start_time'),
            'end_time'                  => (string) $this->request->getPost('end_time'),
            'is_overnight'              => (string) $this->request->getPost('is_overnight'),
            'checkin_open_before_min'   => (string) $this->request->getPost('checkin_open_before_min'),
            'checkout_close_after_min'  => (string) $this->request->getPost('checkout_close_after_min'),
            'late_tolerance_min'        => (string) $this->request->getPost('late_tolerance_min'),
            'early_leave_tolerance_min' => (string) $this->request->getPost('early_leave_tolerance_min'),
            'break_start'               => (string) $this->request->getPost('break_start'),
            'break_duration_min'        => (string) $this->request->getPost('break_duration_min'),
            'min_work_min'              => (string) $this->request->getPost('min_work_min'),
            'overtime_min_min'          => (string) $this->request->getPost('overtime_min_min'),
            'overtime_step_min'         => (string) $this->request->getPost('overtime_step_min'),
            'is_active'                 => (string) $this->request->getPost('is_active'),
        ];
    }

    /**
     * Mengalihkan kembali ke form dengan input dan pesan kesalahan.
     *
     * @param string      $path    path form tujuan
     * @param string|null $message pesan kesalahan service, atau null untuk error validasi
     *
     * @return RedirectResponse pengalihan ke form
     */
    private function backToForm(string $path, ?string $message = null): RedirectResponse
    {
        $response = redirect()
            ->to(site_url($path))
            ->withInput();

        if ($message !== null) {
            return $response->with('error', $message);
        }

        return $response->with('errors', $this->validator->getErrors());
    }

    /**
     * Menerjemahkan hasil penyimpanan menjadi pesan kesalahan.
     *
     * @param ShiftSaveResult $result hasil penyimpanan selain Saved/NotFound
     *
     * @return string pesan untuk flash error
     */
    private function saveErrorMessage(ShiftSaveResult $result): string
    {
        return match ($result) {
            ShiftSaveResult::DuplicateCode   => 'Kode shift sudah digunakan.',
            ShiftSaveResult::InvalidCode     => 'Kode shift wajib diisi, maksimal 20 karakter, dan hanya boleh berisi huruf, angka, titik, garis bawah, atau tanda hubung.',
            ShiftSaveResult::InvalidName     => 'Nama shift wajib diisi dan maksimal 100 karakter.',
            ShiftSaveResult::InvalidTime     => 'Jam masuk dan jam pulang wajib berformat HH:MM dan tidak boleh sama.',
            ShiftSaveResult::InvalidOvernight => 'Jam pulang lebih kecil dari jam masuk hanya sah untuk shift lintas hari, dan shift lintas hari wajib memiliki jam pulang lebih kecil dari jam masuk.',
            ShiftSaveResult::InvalidBreak    => 'Istirahat harus berada di dalam rentang shift dan memiliki jam mulai bila durasinya lebih dari nol.',
            ShiftSaveResult::InvalidNumber        => 'Nilai menit harus berupa bilangan bulat antara 0 dan 65535.',
            ShiftSaveResult::InvalidColor          => 'Warna harus berformat #RRGGBB (enam digit heksadesimal).',
            ShiftSaveResult::InvalidDefaultDay     => 'Hari default hanya boleh dipilih dari Senin sampai Minggu.',
            ShiftSaveResult::DuplicateDefaultDay   => 'Salah satu hari default sudah dipakai shift aktif lain. Satu hari hanya boleh menjadi default satu shift aktif.',
            default                                => 'Shift gagal disimpan.',
        };
    }

    /**
     * Memilih status filter yang valid.
     *
     * @return string `active`, `inactive`, atau string kosong untuk semua
     */
    private function selectedStatus(): string
    {
        $status = trim((string) $this->request->getGet('status'));

        return in_array($status, ['active', 'inactive'], true) ? $status : '';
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
