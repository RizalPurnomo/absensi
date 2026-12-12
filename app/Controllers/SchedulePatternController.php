<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\Schedule\PatternCycle;
use App\Domain\Schedule\PatternDeleteResult;
use App\Domain\Schedule\PatternSaveResult;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Mengelola pola jadwal mingguan dan rotasi dari area Schedule.
 *
 * Layer: Controller. Daftar, form, dan aksi hapus hanya meneruskan input
 * tervalidasi ke `SchedulePatternService`; aturan pegawai, tanggal, siklus,
 * Senin untuk pola mingguan, komposisi hari, dan tumpang tindih berada di
 * service.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-2 dan docs/UI_REPORTS.md bagian 7.3.
 */
final class SchedulePatternController extends BaseController
{
    /** Aturan validasi permukaan form pola. */
    private const RULES = [
        'employee_id'    => 'required|is_natural_no_zero',
        'effective_from' => 'required|valid_date[Y-m-d]',
        'effective_to'   => 'permit_empty|valid_date[Y-m-d]',
        'cycle_days'     => 'required|is_natural_no_zero',
    ];

    /**
     * Menampilkan daftar pola dengan pencarian dan filter departemen.
     *
     * @return string HTML halaman daftar pola
     */
    public function index(): string
    {
        $search       = trim((string) $this->request->getGet('q'));
        $departmentId = $this->selectedDepartmentId();
        $page         = max(1, (int) $this->request->getGet('page'));
        $perPage      = (int) config(Pager::class)->perPage;
        $service      = Services::schedulePatternService();
        $result       = $service->list($search, $departmentId, $page, $perPage);

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('schedules/patterns/index', [
            'items'        => $result['items'],
            'total'        => $result['total'],
            'search'       => $search,
            'departmentId' => $departmentId,
            'departments'  => $service->departmentOptions(),
            'pager'        => $pager,
        ]);
    }

    /**
     * Menampilkan form pola baru.
     *
     * @return string HTML form pola
     */
    public function new(): string
    {
        return $this->renderForm(null);
    }

    /**
     * Menyimpan pola baru setelah validasi server.
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     */
    public function create(): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()
                ->to(site_url('schedules/patterns/new'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $result = Services::schedulePatternService()->create(
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result !== PatternSaveResult::Saved) {
            return redirect()
                ->to(site_url('schedules/patterns/new'))
                ->withInput()
                ->with('error', $this->saveErrorMessage($result));
        }

        return redirect()
            ->to(site_url('schedules/patterns'))
            ->with('success', 'Pola jadwal berhasil ditambahkan.');
    }

    /**
     * Menampilkan form perubahan pola.
     *
     * @param int $id ID pola
     *
     * @return string HTML form pola
     *
     * @throws PageNotFoundException bila pola tidak ditemukan
     */
    public function edit(int $id): string
    {
        $pattern = Services::schedulePatternService()->find($id);

        if ($pattern === null) {
            throw PageNotFoundException::forPageNotFound('Pola jadwal tidak ditemukan.');
        }

        return $this->renderForm($pattern);
    }

    /**
     * Menyimpan perubahan pola dan mengganti komposisi harinya.
     *
     * @param int $id ID pola
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     *
     * @throws PageNotFoundException bila pola tidak ditemukan
     */
    public function update(int $id): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()
                ->to(site_url('schedules/patterns/' . $id . '/edit'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $result = Services::schedulePatternService()->update(
            $id,
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === PatternSaveResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Pola jadwal tidak ditemukan.');
        }

        if ($result !== PatternSaveResult::Saved) {
            return redirect()
                ->to(site_url('schedules/patterns/' . $id . '/edit'))
                ->withInput()
                ->with('error', $this->saveErrorMessage($result));
        }

        return redirect()
            ->to(site_url('schedules/patterns'))
            ->with('success', 'Pola jadwal berhasil diperbarui.');
    }

    /**
     * Menghapus pola beserta komposisi harinya.
     *
     * Jadwal yang sudah pernah digenerate tidak ikut dihapus; generator
     * berikutnya hanya berhenti memperbarui tanggal setelah pola hilang.
     *
     * @param int $id ID pola
     *
     * @return RedirectResponse pengalihan kembali ke daftar pola
     *
     * @throws PageNotFoundException bila pola tidak ditemukan
     */
    public function delete(int $id): RedirectResponse
    {
        $result = Services::schedulePatternService()->delete(
            $id,
            $this->now(),
            $this->auditActor(),
        );

        if ($result === PatternDeleteResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Pola jadwal tidak ditemukan.');
        }

        return redirect()
            ->to(site_url('schedules/patterns'))
            ->with('success', 'Pola jadwal berhasil dihapus.');
    }

    /**
     * Merender form tambah atau ubah pola.
     *
     * @param array<string, mixed>|null $pattern baris pola beserta `days`, atau null untuk tambah
     *
     * @return string HTML form pola
     */
    private function renderForm(?array $pattern): string
    {
        $service = Services::schedulePatternService();

        return view('schedules/patterns/form', [
            'pattern'    => $pattern,
            'isEdit'     => $pattern !== null,
            'employees'  => $service->employeeOptions(),
            'shifts'     => $service->shiftOptions(),
            'maxCycle'   => PatternCycle::MAX_CYCLE_DAYS,
            'weeklyDays' => PatternCycle::WEEKLY_DAYS,
        ]);
    }

    /**
     * Mengambil nilai form pola dari request.
     *
     * @return array<string, mixed> nilai mentah yang akan dinormalisasi service
     */
    private function formInput(): array
    {
        return [
            'employee_id'    => (string) $this->request->getPost('employee_id'),
            'effective_from' => (string) $this->request->getPost('effective_from'),
            'effective_to'   => (string) $this->request->getPost('effective_to'),
            'cycle_days'     => (string) $this->request->getPost('cycle_days'),
            'days'           => $this->request->getPost('days'),
        ];
    }

    /**
     * Menerjemahkan hasil penyimpanan menjadi pesan kesalahan.
     *
     * @param PatternSaveResult $result hasil validasi service
     *
     * @return string pesan untuk flash error
     */
    private function saveErrorMessage(PatternSaveResult $result): string
    {
        return match ($result) {
            PatternSaveResult::InvalidEmployee    => 'Pegawai tidak ditemukan atau sudah nonaktif.',
            PatternSaveResult::InvalidDate        => 'Tanggal mulai/selesai harus berformat YYYY-MM-DD dan valid.',
            PatternSaveResult::InvalidRange       => 'Tanggal selesai tidak boleh lebih awal dari tanggal mulai.',
            PatternSaveResult::InvalidCycle       => 'Panjang siklus harus antara ' . PatternCycle::MIN_CYCLE_DAYS . ' dan ' . PatternCycle::MAX_CYCLE_DAYS . ' hari.',
            PatternSaveResult::InvalidWeeklyStart => 'Pola mingguan wajib dimulai pada hari Senin.',
            PatternSaveResult::InvalidDay         => 'Setiap hari pada siklus wajib diisi shift yang valid atau OFF.',
            PatternSaveResult::Overlap            => 'Rentang tanggal bertumpang tindih dengan pola lain pegawai tersebut.',
            default                               => 'Pola jadwal gagal disimpan.',
        };
    }

    /**
     * Memilih departemen filter yang valid dari query string.
     *
     * @return int|null ID departemen positif, atau null untuk semua
     */
    private function selectedDepartmentId(): ?int
    {
        $departmentId = (int) $this->request->getGet('department');

        return $departmentId > 0 ? $departmentId : null;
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
