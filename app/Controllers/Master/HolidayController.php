<?php

declare(strict_types=1);

namespace App\Controllers\Master;

use App\Controllers\BaseController;
use App\Domain\Holiday\HolidayDeleteResult;
use App\Domain\Holiday\HolidaySaveResult;
use App\Domain\Holiday\HolidayType;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Mengelola kalender libur dari halaman admin/HR.
 *
 * Layer: Controller. Daftar, form, dan aksi hapus hanya meneruskan input
 * tervalidasi ke `HolidayService`; aturan keunikan tanggal per lingkup dan
 * pemicu hitung ulang berada di service.
 *
 * Aturan bisnis: docs/PRD.md FR-MD-3 dan docs/UI_REPORTS.md A7.1.
 */
final class HolidayController extends BaseController
{
    /** Batas tahun paling awal yang dapat difilter. */
    private const MIN_FILTER_YEAR = 1900;

    /** Batas tahun paling akhir yang dapat difilter. */
    private const MAX_FILTER_YEAR = 2100;

    /** Aturan validasi form hari libur. */
    private const RULES = [
        'holiday_date'  => 'required|valid_date[Y-m-d]',
        'name'          => 'required|max_length[150]',
        'type'          => 'required|in_list[national,joint_leave,company]',
        'department_id' => 'permit_empty|is_natural_no_zero',
    ];

    /**
     * Menampilkan daftar hari libur dengan pencarian dan filter.
     *
     * @return string HTML halaman daftar hari libur
     */
    public function index(): string
    {
        $search  = trim((string) $this->request->getGet('q'));
        $type    = $this->selectedType();
        $scope   = $this->selectedScope();
        $year    = $this->selectedYear();
        $page    = max(1, (int) $this->request->getGet('page'));
        $perPage = (int) config(Pager::class)->perPage;
        $service = Services::holidayService();
        $result  = $service->list($search, $type, $scope, $year, $page, $perPage);

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('holidays/index', [
            'items'       => $result['items'],
            'total'       => $result['total'],
            'search'      => $search,
            'type'        => $type,
            'scope'       => $scope,
            'year'        => $year,
            'departments' => $service->formOptions(),
            'pager'       => $pager,
        ]);
    }

    /**
     * Menampilkan form hari libur baru.
     *
     * @return string HTML form hari libur
     */
    public function new(): string
    {
        return $this->renderForm(null);
    }

    /**
     * Menyimpan hari libur baru setelah validasi server.
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     */
    public function create(): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()
                ->to(site_url('holidays/new'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $result = Services::holidayService()->create(
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === HolidaySaveResult::Saved) {
            return redirect()
                ->to(site_url('holidays'))
                ->with('success', 'Hari libur berhasil ditambahkan.');
        }

        return redirect()
            ->to(site_url('holidays/new'))
            ->withInput()
            ->with('error', $this->saveErrorMessage($result));
    }

    /**
     * Menampilkan form perubahan hari libur.
     *
     * @param int $id ID hari libur
     *
     * @return string HTML form hari libur
     *
     * @throws PageNotFoundException bila hari libur tidak ditemukan
     */
    public function edit(int $id): string
    {
        $holiday = Services::holidayService()->find($id);

        if ($holiday === null) {
            throw PageNotFoundException::forPageNotFound('Hari libur tidak ditemukan.');
        }

        return $this->renderForm($holiday);
    }

    /**
     * Menyimpan perubahan hari libur setelah validasi server.
     *
     * @param int $id ID hari libur
     *
     * @return RedirectResponse pengalihan ke daftar atau kembali ke form
     *
     * @throws PageNotFoundException bila hari libur tidak ditemukan
     */
    public function update(int $id): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()
                ->to(site_url('holidays/' . $id . '/edit'))
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $result = Services::holidayService()->update(
            $id,
            $this->formInput(),
            $this->now(),
            $this->auditActor(),
        );

        if ($result === HolidaySaveResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Hari libur tidak ditemukan.');
        }

        if ($result === HolidaySaveResult::Saved) {
            return redirect()
                ->to(site_url('holidays'))
                ->with('success', 'Hari libur berhasil diperbarui.');
        }

        return redirect()
            ->to(site_url('holidays/' . $id . '/edit'))
            ->withInput()
            ->with('error', $this->saveErrorMessage($result));
    }

    /**
     * Menghapus hari libur lalu memicu hitung ulang tanggal tersebut.
     *
     * @param int $id ID hari libur
     *
     * @return RedirectResponse pengalihan kembali ke daftar hari libur
     *
     * @throws PageNotFoundException bila hari libur tidak ditemukan
     */
    public function delete(int $id): RedirectResponse
    {
        $result = Services::holidayService()->delete(
            $id,
            $this->now(),
            $this->auditActor(),
        );

        if ($result === HolidayDeleteResult::NotFound) {
            throw PageNotFoundException::forPageNotFound('Hari libur tidak ditemukan.');
        }

        return redirect()
            ->to(site_url('holidays'))
            ->with('success', 'Hari libur berhasil dihapus.');
    }

    /**
     * Merender form tambah atau ubah hari libur.
     *
     * @param array<string, mixed>|null $holiday baris hari libur, atau null untuk tambah
     *
     * @return string HTML form hari libur
     */
    private function renderForm(?array $holiday): string
    {
        return view('holidays/form', [
            'holiday'     => $holiday,
            'isEdit'      => $holiday !== null,
            'types'       => HolidayType::cases(),
            'departments' => Services::holidayService()->formOptions(),
        ]);
    }

    /**
     * Mengambil nilai form hari libur dari request.
     *
     * @return array<string, mixed> nilai mentah yang akan dinormalisasi service
     */
    private function formInput(): array
    {
        return [
            'holiday_date'  => (string) $this->request->getPost('holiday_date'),
            'name'          => (string) $this->request->getPost('name'),
            'type'          => (string) $this->request->getPost('type'),
            'department_id' => (string) $this->request->getPost('department_id'),
        ];
    }

    /**
     * Menerjemahkan hasil penyimpanan menjadi pesan kesalahan.
     *
     * @param HolidaySaveResult $result hasil penyimpanan selain Saved/NotFound
     *
     * @return string pesan untuk flash error
     */
    private function saveErrorMessage(HolidaySaveResult $result): string
    {
        return match ($result) {
            HolidaySaveResult::DuplicateScope    => 'Tanggal tersebut sudah terdaftar untuk lingkup yang sama.',
            HolidaySaveResult::InvalidDepartment => 'Departemen yang dipilih tidak ditemukan.',
            HolidaySaveResult::InvalidType       => 'Jenis hari libur tidak dikenal.',
            HolidaySaveResult::InvalidDate       => 'Tanggal harus berformat YYYY-MM-DD dan valid.',
            HolidaySaveResult::InvalidData       => 'Nama hari libur wajib diisi dan maksimal 150 karakter.',
            default                              => 'Hari libur gagal disimpan.',
        };
    }

    /**
     * Memilih jenis libur yang valid dari query string.
     *
     * @return string nilai enum, atau string kosong untuk semua jenis
     */
    private function selectedType(): string
    {
        $type = trim((string) $this->request->getGet('type'));

        return HolidayType::tryFrom($type) !== null ? $type : '';
    }

    /**
     * Memilih lingkup filter yang valid: `global`, ID departemen, atau semua.
     *
     * @return string nilai filter lingkup, atau string kosong
     */
    private function selectedScope(): string
    {
        $scope = trim((string) $this->request->getGet('scope'));

        if ($scope === 'global') {
            return $scope;
        }

        return ctype_digit($scope) && (int) $scope > 0 ? $scope : '';
    }

    /**
     * Memilih tahun filter yang valid.
     *
     * @return int|null tahun antara 1900 dan 2100, atau null bila kosong/tidak valid
     */
    private function selectedYear(): ?int
    {
        $year = trim((string) $this->request->getGet('year'));

        if (! ctype_digit($year) || mb_strlen($year) !== 4) {
            return null;
        }

        $value = (int) $year;

        return $value >= self::MIN_FILTER_YEAR && $value <= self::MAX_FILTER_YEAR ? $value : null;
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
