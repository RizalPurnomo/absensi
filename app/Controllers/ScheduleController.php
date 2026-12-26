<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\Schedule\ScheduleAssignResult;
use App\Services\ScheduleService;
use CodeIgniter\HTTP\RedirectResponse;
use Config\App;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Menampilkan grid jadwal bulanan dan menyimpan penugasan shift manual.
 *
 * Layer: Controller. Grid dan aturan penugasan berada di `ScheduleService`;
 * controller hanya membaca filter, meneruskan input tervalidasi, dan memilih
 * pesan/flash. Supervisor hanya dapat melihat grid departemennya sendiri.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-1 dan docs/UI_REPORTS.md bagian 7.1/7.3.
 */
final class ScheduleController extends BaseController
{
    /** Role yang hanya boleh melihat dan dibatasi ke departemennya. */
    private const ROLE_SUPERVISOR = 'supervisor';

    /** Aturan validasi permukaan form penugasan jadwal. */
    private const RULES = [
        'department_id'    => 'permit_empty|is_natural_no_zero',
        'date_from'        => 'required|regex_match[/^\d{4}-\d{2}-\d{2}$/]',
        'date_to'          => 'required|regex_match[/^\d{4}-\d{2}-\d{2}$/]',
        'shift_id'         => 'permit_empty|regex_match[/^(off|\d+)$/]',
        'override_holiday' => 'permit_empty|in_list[0,1]',
        'month'            => 'permit_empty|regex_match[/^\d{4}-\d{2}$/]',
    ];

    /** Aturan validasi permintaan generate dari pola. */
    private const GENERATE_RULES = [
        'month'         => 'required|regex_match[/^\d{4}-\d{2}$/]',
        'department_id' => 'permit_empty|is_natural_no_zero',
    ];

    /**
     * Menampilkan grid jadwal satu bulan beserta form penugasan.
     *
     * Supervisor dipaksa melihat departemennya sendiri dari sesi, bukan dari
     * query string, dan tidak menerima form penugasan.
     *
     * @return string HTML halaman grid jadwal
     */
    public function index(): string
    {
        $now          = $this->now();
        $departmentId = $this->selectedDepartmentId();
        $month        = trim((string) $this->request->getGet('month'));
        $grid         = Services::scheduleService()->grid($departmentId, $month, $now);
        $canEdit      = $this->canEdit();

        $dateFrom = $this->validDate((string) $this->request->getGet('date_from'));
        $dateTo   = $this->validDate((string) $this->request->getGet('date_to'));

        if ($dateFrom === '' && $this->canEdit()) {
            $dateFrom = $this->validDate((string) $this->request->getGet('date'));
            $dateTo   = $dateFrom;
        }

        $employeeId = max(0, (int) $this->request->getGet('employee'));

        return view('schedules/index', [
            'grid'                => $grid,
            'departmentId'        => $departmentId,
            'departments'         => $grid['departments'],
            'shifts'              => $grid['shifts'],
            'holidayDates'        => $grid['holiday_dates'],
            'holidayScope'        => $grid['holiday_scope'],
            'indicators'          => $grid['indicators'],
            'employeeOptions'     => $canEdit ? Services::scheduleService()->employeeOptions($departmentId) : [],
            'selectedEmployeeIds' => $canEdit && $employeeId > 0 ? [$employeeId] : [],
            'dateFrom'            => $dateFrom,
            'dateTo'              => $dateTo,
            'canEdit'             => $canEdit,
            'isSupervisor'        => $this->isSupervisor(),
        ]);
    }

    /**
     * Menyimpan satu sel jadwal dari aksi klik (paint) pada grid.
     *
     * Endpoint AJAX untuk admin/HR. Mengembalikan JSON agar grid dapat
     * memperbarui sel tanpa reload penuh. Supervisor ditolak oleh filter role.
     *
     * @return \CodeIgniter\HTTP\ResponseInterface respons JSON hasil penyimpanan
     */
    public function paint(): \CodeIgniter\HTTP\ResponseInterface
    {
        $payload = [
            'employee_id'        => (string) $this->request->getPost('employee_id'),
            'work_date'          => (string) $this->request->getPost('work_date'),
            'shift_id'           => (string) $this->request->getPost('shift_id'),
            'override_holiday'   => (string) $this->request->getPost('override_holiday'),
            'confirmed_override' => (string) $this->request->getPost('confirmed_override'),
        ];

        $result = Services::scheduleService()->paint($payload, $this->now());
        $status = $result['status'];
        $http   = match ($status) {
            'saved', 'noop', 'confirm_override' => 200,
            default => 422,
        };

        return $this->response
            ->setStatusCode($http)
            ->setJSON($result + ['csrf_hash' => csrf_hash()]);
    }

    /**
     * Menyimpan penugasan shift untuk satu atau banyak pegawai.
     *
     * @return RedirectResponse pengalihan kembali ke grid dengan flash hasil
     */
    public function assign(): RedirectResponse
    {
        $month        = $this->postedMonth();
        $departmentId = $this->postedDepartmentId();

        if (! $this->validate(self::RULES)) {
            return $this->backToGrid($month, $departmentId)
                ->with('errors', $this->validator->getErrors())
                ->withInput();
        }

        $employeeIds = $this->request->getPost('employee_ids');
        $result      = Services::scheduleService()->assign([
            'employee_ids'     => is_array($employeeIds) ? $employeeIds : [$employeeIds],
            'department_id'    => (string) $this->request->getPost('department_id'),
            'date_from'        => (string) $this->request->getPost('date_from'),
            'date_to'          => (string) $this->request->getPost('date_to'),
            'shift_id'         => (string) $this->request->getPost('shift_id'),
            'override_holiday' => (string) $this->request->getPost('override_holiday'),
        ], $this->now());

        if ($result !== ScheduleAssignResult::Saved) {
            return $this->backToGrid($month, $departmentId)
                ->with('error', $this->errorMessage($result))
                ->withInput();
        }

        return redirect()
            ->to($this->gridUrl($month, $departmentId))
            ->with('success', 'Jadwal berhasil disimpan. Hari yang berubah masuk antrian hitung ulang.');
    }

    /**
     * Menerapkan shift default hari ke sel kosong pada bulan yang dipilih.
     *
     * Hanya admin/HR. Hanya sel kosong yang diisi; sel berisi tidak diubah.
     * Konfirmasi dilakukan di sisi UI sebelum request dikirim.
     *
     * @return RedirectResponse pengalihan kembali ke grid dengan flash hasil
     */
    public function applyDefaults(): RedirectResponse
    {
        $month        = $this->postedMonth();
        $departmentId = $this->postedDepartmentId();

        $result = Services::scheduleService()->applyDefaults($departmentId, $month, $this->now());
        $status = $result['status'];

        if ($status === 'saved') {
            return $this->backToGrid($month, $departmentId)->with('success', $result['message']);
        }

        if ($status === 'noop') {
            return $this->backToGrid($month, $departmentId)->with('warning', $result['message']);
        }

        return $this->backToGrid($month, $departmentId)->with('error', $result['message']);
    }

    /**
     * Membuat jadwal satu bulan dari pola mingguan/rotasi.
     *
     * Hanya admin/HR yang dapat memicu generate. Baris manual/import tidak
     * ditimpa; ringkasan hasil ditampilkan sebagai flash message.
     *
     * @return RedirectResponse pengalihan kembali ke grid dengan flash hasil
     */
    public function generate(): RedirectResponse
    {
        if (! $this->validate(self::GENERATE_RULES)) {
            return $this->backToGrid('', null)->with('errors', $this->validator->getErrors());
        }

        $month        = $this->postedMonth();
        $departmentId = $this->postedDepartmentId();

        try {
            $summary = Services::scheduleGenerator()->generateMonth(
                $month,
                $this->now(),
                null,
                $departmentId,
            );
        } catch (InvalidArgumentException) {
            return $this->backToGrid('', $departmentId)
                ->with('error', 'Bulan yang diminta tidak valid.');
        }

        return $this->backToGrid($month, $departmentId)
            ->with('success', 'Generate dari pola selesai: ' . $summary->describe());
    }

    /**
     * Menerjemahkan hasil penugasan selain Saved menjadi pesan kesalahan.
     *
     * @param ScheduleAssignResult $result hasil validasi service
     *
     * @return string pesan untuk flash error
     */
    private function errorMessage(ScheduleAssignResult $result): string
    {
        return match ($result) {
            ScheduleAssignResult::EmptySelection   => 'Pilih minimal satu pegawai atau pilih departemen untuk penugasan massal.',
            ScheduleAssignResult::InvalidEmployee  => 'Pegawai tidak ditemukan atau sudah nonaktif.',
            ScheduleAssignResult::InvalidDepartment => 'Departemen yang dipilih tidak ditemukan.',
            ScheduleAssignResult::InvalidShift     => 'Shift yang dipilih tidak ditemukan atau sudah nonaktif.',
            ScheduleAssignResult::InvalidDate      => 'Tanggal mulai dan selesai wajib berformat YYYY-MM-DD dan valid.',
            ScheduleAssignResult::InvalidRange     => 'Tanggal selesai tidak boleh lebih awal dari tanggal mulai dan rentang maksimal ' . ScheduleService::MAX_RANGE_DAYS . ' hari.',
            ScheduleAssignResult::NotAllowed       => 'Pegawai berada di luar departemen yang dipilih.',
            default                                => 'Jadwal gagal disimpan.',
        };
    }

    /**
     * Mengalihkan kembali ke grid pada bulan dan departemen yang sama.
     *
     * @param string   $month        bulan `Y-m`, atau string kosong
     * @param int|null $departmentId ID departemen, atau null
     *
     * @return RedirectResponse pengalihan ke grid
     */
    private function backToGrid(string $month, ?int $departmentId): RedirectResponse
    {
        return redirect()->to($this->gridUrl($month, $departmentId));
    }

    /**
     * Menyusun URL grid dengan filter bulan dan departemen.
     *
     * @param string   $month        bulan `Y-m`, atau string kosong
     * @param int|null $departmentId ID departemen, atau null
     *
     * @return string URL grid
     */
    private function gridUrl(string $month, ?int $departmentId): string
    {
        $params = [];

        if ($month !== '') {
            $params['month'] = $month;
        }

        if ($departmentId !== null && $departmentId > 0) {
            $params['department'] = $departmentId;
        }

        $query = $params === [] ? '' : '?' . http_build_query($params);

        return site_url('schedules') . $query;
    }

    /**
     * Mengambil bulan dari form yang dikirim saat penyimpanan.
     *
     * @return string bulan `Y-m`, atau string kosong bila tidak valid
     */
    private function postedMonth(): string
    {
        $month = trim((string) $this->request->getPost('month'));

        return preg_match('/^\d{4}-\d{2}$/', $month) === 1 ? $month : '';
    }

    /**
     * Mengambil departemen dari form yang dikirim saat penyimpanan.
     *
     * @return int|null ID departemen positif, atau null
     */
    private function postedDepartmentId(): ?int
    {
        $departmentId = (int) $this->request->getPost('department_id');

        return $departmentId > 0 ? $departmentId : null;
    }

    /**
     * Mengambil tanggal dari query string bila formatnya sah.
     *
     * @param string $value nilai tanggal mentah
     *
     * @return string tanggal `Y-m-d`, atau string kosong bila tidak valid
     */
    private function validDate(string $value): string
    {
        $value = trim($value);
        $date  = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if (! $date instanceof DateTimeImmutable || $date->format('Y-m-d') !== $value) {
            return '';
        }

        return $date->format('Y-m-d');
    }

    /**
     * Menentukan batas departemen yang boleh dilihat pengguna saat ini.
     *
     * @return int|null ID departemen supervisor (0 bila tidak ada), atau null untuk admin/HR
     */
    private function selectedDepartmentId(): ?int
    {
        if ($this->isSupervisor()) {
            $departmentId = $this->currentUser()['department_id'] ?? null;

            return $departmentId === null ? 0 : (int) $departmentId;
        }

        $departmentId = (int) $this->request->getGet('department');

        return $departmentId > 0 ? $departmentId : null;
    }

    /**
     * Menandakan apakah pengguna boleh mengubah jadwal.
     *
     * @return bool true untuk admin/HR, false untuk supervisor
     */
    private function canEdit(): bool
    {
        return ! $this->isSupervisor();
    }

    /**
     * Menandakan apakah pengguna saat ini berperan supervisor.
     *
     * @return bool true bila role pengguna `supervisor`
     */
    private function isSupervisor(): bool
    {
        return (string) ($this->currentUser()['role'] ?? '') === self::ROLE_SUPERVISOR;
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
