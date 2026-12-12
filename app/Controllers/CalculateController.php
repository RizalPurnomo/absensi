<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\Attendance\AttendanceOverrideResult;
use App\Domain\Attendance\AttendanceStatus;
use App\Domain\Attendance\PayrollPeriodResult;
use App\Domain\Attendance\PeriodRange;
use App\Services\CalculateService;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Menampilkan halaman Calculate dan menjalankan hitung ulang, override, serta
 * kunci/buka kunci periode payroll.
 *
 * Layer: Controller. Batas tanggal, aturan koreksi, pencatatan audit, dan
 * penguncian baris berada di `CalculateService`; controller hanya membaca
 * filter, memvalidasi bentuk masukan, dan memilih flash message.
 *
 * Aturan bisnis: docs/UI_REPORTS.md §7.1/§7.3 dan docs/BUSINESS_RULES.md §5.
 */
final class CalculateController extends BaseController
{
    /** Role yang boleh membuka kunci dan memaksa kunci periode. */
    private const ROLE_ADMIN = 'admin';

    /** Aturan validasi filter periode dan departemen. */
    private const PERIOD_RULES = [
        'period_start'  => 'required|valid_date[Y-m-d]',
        'period_end'    => 'required|valid_date[Y-m-d]',
        'department_id' => 'permit_empty|is_natural_no_zero',
    ];

    /** Aturan validasi kunci periode. */
    private const LOCK_RULES = [
        'period_start'  => 'required|valid_date[Y-m-d]',
        'period_end'    => 'required|valid_date[Y-m-d]',
        'lock_note'     => 'permit_empty|max_length[255]',
        'force'         => 'permit_empty|in_list[0,1]',
    ];

    /**
     * Menampilkan data halaman Calculate pada periode terpilih.
     *
     * @return string HTML halaman Calculate
     */
    public function index(): string
    {
        $now          = $this->now();
        $period       = $this->selectedPeriod($now);
        $departmentId = $this->selectedDepartmentId();
        $page         = max(1, (int) $this->request->getGet('page'));
        $perPage      = (int) config(Pager::class)->perPage;
        $overview     = Services::calculateService()->overview($period, $departmentId, $page, $perPage);

        $pager = Services::pager();
        $pager->makeLinks(
            $overview['page'],
            $overview['perPage'],
            $overview['totalCorrections'],
            'bootstrap_full',
        );

        return view('calculate/index', [
            'periodStart'      => $period->start(),
            'periodEnd'        => $period->end(),
            'departmentId'     => $departmentId,
            'corrections'      => $overview['corrections'],
            'totalCorrections' => $overview['totalCorrections'],
            'withoutSchedule'  => $overview['withoutSchedule'],
            'queueCount'       => $overview['queueCount'],
            'runs'             => $overview['runs'],
            'periods'          => $overview['periods'],
            'departments'      => $overview['departments'],
            'currentPeriod'    => $overview['period'],
            'pendingCount'     => $overview['pendingCount'],
            'pager'            => $pager,
            'isAdmin'          => $this->isAdmin(),
            'statuses'         => AttendanceStatus::cases(),
        ]);
    }

    /**
     * Mengantrikan hitung ulang seluruh pegawai pada periode dan departemen.
     *
     * @return RedirectResponse pengalihan kembali ke halaman Calculate
     */
    public function enqueue(): RedirectResponse
    {
        if (! $this->validate(self::PERIOD_RULES)) {
            return $this->backToCalculate(null, null)->with('errors', $this->validator->getErrors());
        }

        $period = $this->postedPeriod();

        if ($period === null) {
            return $this->backToCalculate(null, null)
                ->with('error', 'Periode tidak valid atau melebihi ' . PeriodRange::MAX_DAYS . ' hari.');
        }

        $departmentId = $this->postedDepartmentId();
        $count        = Services::calculateService()->enqueuePeriod($period, $departmentId, $this->now());

        return $this->backToCalculate($period, $departmentId)
            ->with('success', 'Hitung ulang diantrikan untuk ' . $count . ' pasangan pegawai-tanggal.');
    }

    /**
     * Menyimpan override manual satu baris kehadiran.
     *
     * @return RedirectResponse pengalihan kembali ke halaman Calculate
     */
    public function override(): RedirectResponse
    {
        if (! $this->validate($this->overrideRules())) {
            return $this->backToPostedPeriod()->with('errors', $this->validator->getErrors());
        }

        $user   = $this->currentUser();
        $result = Services::calculateService()->override(
            (int) $this->request->getPost('employee_id'),
            (string) $this->request->getPost('work_date'),
            [
                'status'              => (string) $this->request->getPost('status'),
                'late_minutes'        => (string) $this->request->getPost('late_minutes'),
                'early_leave_minutes' => (string) $this->request->getPost('early_leave_minutes'),
                'work_minutes'        => (string) $this->request->getPost('work_minutes'),
                'overtime_minutes'    => (string) $this->request->getPost('overtime_minutes'),
                'manual_note'         => (string) $this->request->getPost('manual_note'),
            ],
            isset($user['id']) ? (int) $user['id'] : null,
            $this->request->getIPAddress(),
            $this->now(),
        );

        if ($result === AttendanceOverrideResult::Saved) {
            return $this->backToPostedPeriod()
                ->with('success', 'Override manual tersimpan dan tercatat di audit log.');
        }

        return $this->backToPostedPeriod()->with('error', $this->overrideErrorMessage($result));
    }

    /**
     * Mengunci periode payroll terpilih.
     *
     * @return RedirectResponse pengalihan kembali ke halaman Calculate
     */
    public function lock(): RedirectResponse
    {
        if (! $this->validate(self::LOCK_RULES)) {
            return $this->backToPostedPeriod()->with('errors', $this->validator->getErrors());
        }

        $period = $this->postedPeriod();

        if ($period === null) {
            return $this->backToPostedPeriod()
                ->with('error', 'Periode tidak valid atau melebihi ' . PeriodRange::MAX_DAYS . ' hari.');
        }

        $user   = $this->currentUser();
        $result = Services::calculateService()->lockPeriod(
            $period,
            isset($user['id']) ? (int) $user['id'] : 0,
            (string) ($user['role'] ?? ''),
            (int) $this->request->getPost('force') === 1,
            (string) $this->request->getPost('lock_note'),
            $this->request->getIPAddress(),
            $this->now(),
        );

        if ($result === PayrollPeriodResult::Locked) {
            return $this->backToPostedPeriod()
                ->with('success', 'Periode terkunci. Baris kehadiran pada periode ini tidak akan berubah oleh hitung ulang.');
        }

        return $this->backToPostedPeriod()->with('error', $this->lockErrorMessage($result));
    }

    /**
     * Membuka kunci periode payroll; route dibatasi filter role admin.
     *
     * @param int $id ID periode payroll
     *
     * @return RedirectResponse pengalihan kembali ke halaman Calculate
     */
    public function unlock(int $id): RedirectResponse
    {
        $user   = $this->currentUser();
        $result = Services::calculateService()->unlockPeriod(
            $id,
            isset($user['id']) ? (int) $user['id'] : 0,
            (string) ($user['role'] ?? ''),
            $this->request->getIPAddress(),
            $this->now(),
        );

        if ($result === PayrollPeriodResult::Unlocked) {
            return $this->backToPostedPeriod()
                ->with('success', 'Kunci periode dibuka dan tercatat di audit log.');
        }

        return $this->backToPostedPeriod()->with('error', $this->lockErrorMessage($result));
    }

    /**
     * Menyusun aturan validasi form override manual.
     *
     * @return array<string, string> aturan validasi CI4
     */
    private function overrideRules(): array
    {
        return [
            'employee_id'         => 'required|is_natural_no_zero',
            'work_date'           => 'required|valid_date[Y-m-d]',
            'status'              => 'permit_empty|in_list[' . implode(',', AttendanceStatus::values()) . ']',
            'late_minutes'        => 'permit_empty|is_natural',
            'early_leave_minutes' => 'permit_empty|is_natural',
            'work_minutes'        => 'permit_empty|is_natural',
            'overtime_minutes'    => 'permit_empty|is_natural',
            'manual_note'         => 'required|max_length[255]',
        ];
    }

    /**
     * Mengambil periode dari query string, atau bulan berjalan bila tidak valid.
     *
     * @param DateTimeImmutable $now waktu aplikasi
     *
     * @return PeriodRange periode terpilih
     */
    private function selectedPeriod(DateTimeImmutable $now): PeriodRange
    {
        $period = PeriodRange::fromStrings(
            $this->request->getGet('period_start'),
            $this->request->getGet('period_end'),
        );

        if ($period !== null) {
            return $period;
        }

        return PeriodRange::forMonth($now);
    }

    /**
     * Mengambil periode dari form POST yang sudah lolos validasi.
     *
     * @return PeriodRange|null periode valid, atau null bila tanggal tidak sah
     */
    private function postedPeriod(): ?PeriodRange
    {
        return PeriodRange::fromStrings(
            $this->request->getPost('period_start'),
            $this->request->getPost('period_end'),
        );
    }

    /**
     * Mengalihkan kembali ke halaman Calculate untuk periode yang dikirim form.
     *
     * @return RedirectResponse pengalihan ke halaman Calculate
     */
    private function backToPostedPeriod(): RedirectResponse
    {
        return $this->backToCalculate($this->postedPeriod(), $this->postedDepartmentId());
    }

    /**
     * Mengalihkan ke halaman Calculate dengan filter periode dan departemen.
     *
     * @param PeriodRange|null $period       periode yang dipertahankan, atau null
     * @param int|null         $departmentId ID departemen yang dipertahankan, atau null
     *
     * @return RedirectResponse pengalihan ke halaman Calculate
     */
    private function backToCalculate(?PeriodRange $period, ?int $departmentId): RedirectResponse
    {
        $params = [];

        if ($period !== null) {
            $params['period_start'] = $period->start();
            $params['period_end']   = $period->end();
        }

        if ($departmentId !== null && $departmentId > 0) {
            $params['department'] = $departmentId;
        }

        $query = $params === [] ? '' : '?' . http_build_query($params);

        return redirect()->to(site_url('calculate') . $query);
    }

    /**
     * Mengambil filter departemen dari query string.
     *
     * @return int|null ID departemen positif, atau null untuk semua
     */
    private function selectedDepartmentId(): ?int
    {
        $departmentId = (int) $this->request->getGet('department');

        return $departmentId > 0 ? $departmentId : null;
    }

    /**
     * Mengambil departemen dari form POST.
     *
     * @return int|null ID departemen positif, atau null untuk semua
     */
    private function postedDepartmentId(): ?int
    {
        $departmentId = (int) $this->request->getPost('department_id');

        return $departmentId > 0 ? $departmentId : null;
    }

    /**
     * Menandakan apakah pengguna saat ini berperan admin.
     *
     * @return bool true bila role pengguna `admin`
     */
    private function isAdmin(): bool
    {
        return (string) ($this->currentUser()['role'] ?? '') === self::ROLE_ADMIN;
    }

    /**
     * Mengambil data pengguna dari sesi login.
     *
     * @return array<string, mixed> data sesi pengguna, atau array kosong
     */
    private function currentUser(): array
    {
        $user = Services::auth()->currentUser();

        return is_array($user) ? $user : [];
    }

    /**
     * Menerjemahkan hasil override menjadi pesan kesalahan.
     *
     * @param AttendanceOverrideResult $result hasil service selain Saved
     *
     * @return string pesan untuk flash error
     */
    private function overrideErrorMessage(AttendanceOverrideResult $result): string
    {
        return match ($result) {
            AttendanceOverrideResult::NotFound      => 'Baris kehadiran tidak ditemukan. Jalankan hitung ulang terlebih dahulu.',
            AttendanceOverrideResult::Locked        => 'Baris berada pada periode terkunci sehingga tidak dapat diubah.',
            AttendanceOverrideResult::InvalidStatus => 'Status kehadiran tidak dikenal.',
            AttendanceOverrideResult::InvalidMinutes => 'Menit harus berupa bilangan bulat non-negatif.',
            AttendanceOverrideResult::NoteRequired  => 'Catatan manual wajib diisi.',
            AttendanceOverrideResult::InvalidNote   => 'Catatan manual maksimal ' . CalculateService::MAX_NOTE_LENGTH . ' karakter.',
            AttendanceOverrideResult::NoChanges     => 'Isi minimal satu status atau kolom menit yang akan dikoreksi.',
            AttendanceOverrideResult::InvalidDate   => 'Tanggal kerja tidak valid.',
            default                                 => 'Override manual gagal disimpan.',
        };
    }

    /**
     * Menerjemahkan hasil penguncian atau pembukaan kunci menjadi pesan.
     *
     * @param PayrollPeriodResult $result hasil service
     *
     * @return string pesan untuk flash error
     */
    private function lockErrorMessage(PayrollPeriodResult $result): string
    {
        return match ($result) {
            PayrollPeriodResult::NotFound        => 'Periode payroll tidak ditemukan.',
            PayrollPeriodResult::AlreadyLocked   => 'Periode tersebut sudah terkunci.',
            PayrollPeriodResult::AlreadyUnlocked => 'Periode tersebut belum terkunci.',
            PayrollPeriodResult::BlockedByPending => 'Periode masih memiliki baris INCOMPLETE/PENDING. Selesaikan koreksi atau minta admin memaksa dengan catatan.',
            PayrollPeriodResult::NoteRequired    => 'Kunci paksa wajib disertai catatan tertulis.',
            PayrollPeriodResult::InvalidNote     => 'Catatan kunci maksimal ' . CalculateService::MAX_NOTE_LENGTH . ' karakter.',
            PayrollPeriodResult::Forbidden       => 'Hanya admin yang boleh memaksa kunci atau membuka kunci periode.',
            PayrollPeriodResult::InvalidPeriod   => 'Periode tidak valid atau melebihi ' . PeriodRange::MAX_DAYS . ' hari.',
            default                              => 'Kunci periode gagal diproses.',
        };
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
