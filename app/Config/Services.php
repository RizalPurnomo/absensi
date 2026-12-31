<?php

declare(strict_types=1);

namespace Config;

use App\Libraries\Adms\AdmsParser;
use App\Libraries\Adms\AdmsResponseBuilder;
use App\Libraries\Adms\DeviceUserParser;
use App\Libraries\Api\ApiResponder;
use App\Services\Api\ApiLeaveService;
use App\Services\Api\ApiReadService;
use App\Domain\Attendance\AttendanceCalculator;
use App\Domain\Attendance\PunchResolver;
use App\Domain\Device\DevicePresence;
use App\Models\UserModel;
use App\Repositories\AdmsRepository;
use App\Repositories\ApiClientRepository;
use App\Repositories\AttendanceDailyRepository;
use App\Repositories\AttendanceReportRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\CalculationQueueRepository;
use App\Repositories\CalculationRunRepository;
use App\Repositories\DashboardRepository;
use App\Repositories\DepartmentRepository;
use App\Repositories\DeviceRepository;
use App\Repositories\DeviceUserRepository;
use App\Repositories\EmployeeExceptionRepository;
use App\Repositories\EmployeeRepository;
use App\Repositories\ExceptionTypeRepository;
use App\Repositories\HolidayRepository;
use App\Repositories\PayrollPeriodRepository;
use App\Repositories\PinMappingRepository;
use App\Repositories\RawLogRepository;
use App\Repositories\SchedulePatternRepository;
use App\Repositories\ScheduleRepository;
use App\Repositories\SettingRepository;
use App\Repositories\ShiftRepository;
use App\Repositories\SummaryReportRepository;
use App\Repositories\UserRepository;
use App\Services\AdmsService;
use App\Services\AdmsMaintenanceService;
use App\Services\ApiAuthService;
use App\Services\AttendanceReportService;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\CalculateService;
use App\Services\CalculationService;
use App\Services\DashboardService;
use App\Services\DayContextBuilder;
use App\Services\DepartmentService;
use App\Services\DeviceService;
use App\Services\DeviceUserService;
use App\Services\EmployeeExceptionService;
use App\Services\EmployeeNameSyncService;
use App\Services\EmployeeService;
use App\Services\ExceptionTypeService;
use App\Services\HolidayService;
use App\Services\LoginAttemptLimiter;
use App\Services\NavigationService;
use App\Services\PinMappingService;
use App\Services\PolicyFactory;
use App\Services\RawReportService;
use App\Services\ScheduleGenerator;
use App\Services\SchedulePatternService;
use App\Services\ScheduleService;
use App\Services\SettingsService;
use App\Services\ShiftService;
use App\Services\SummaryReportService;
use App\Services\UserService;
use CodeIgniter\Config\BaseService;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    /**
     * Membuat akses data klien API eksternal.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return ApiClientRepository repository tabel `api_clients`
     */
    public static function apiClientRepository(bool $getShared = true): ApiClientRepository
    {
        if ($getShared) {
            return static::getSharedInstance('apiClientRepository');
        }

        return new ApiClientRepository(db_connect());
    }

    /**
     * Membuat layanan autentikasi request API eksternal.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return ApiAuthService layanan validasi token, IP, scope, dan rate limit
     */
    public static function apiAuthService(bool $getShared = true): ApiAuthService
    {
        if ($getShared) {
            return static::getSharedInstance('apiAuthService');
        }

        return new ApiAuthService(self::apiClientRepository(), self::cache());
    }

    /**
     * Membuat pembentuk respons JSON API.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return ApiResponder responder envelope JSON API
     */
    public static function apiResponder(bool $getShared = true): ApiResponder
    {
        if ($getShared) {
            return static::getSharedInstance('apiResponder');
        }

        return new ApiResponder();
    }

    /**
     * Membuat layanan baca data dan laporan untuk endpoint API kepegawaian.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return ApiReadService layanan baca master, Attendance Report, dan Raw Data
     */
    public static function apiReadService(bool $getShared = true): ApiReadService
    {
        if ($getShared) {
            return static::getSharedInstance('apiReadService');
        }

        return new ApiReadService(
            new EmployeeRepository(db_connect()),
            new AttendanceReportRepository(db_connect()),
            new RawLogRepository(db_connect()),
        );
    }

    /**
     * Membuat layanan penerimaan cuti dari aplikasi ecuti.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return ApiLeaveService layanan kirim/ubah/batal cuti dan enqueue ulang
     */
    public static function apiLeaveService(bool $getShared = true): ApiLeaveService
    {
        if ($getShared) {
            return static::getSharedInstance('apiLeaveService');
        }

        $connection = db_connect();

        return new ApiLeaveService(
            new EmployeeExceptionRepository($connection),
            self::calculationService(),
            $connection,
        );
    }

    /**
     * Membuat layanan autentikasi yang dipakai Controller dan Filter.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return AuthService layanan autentikasi
     */
    public static function auth(bool $getShared = true): AuthService
    {
        if ($getShared) {
            return static::getSharedInstance('auth');
        }

        return new AuthService(
            new UserModel(),
            new LoginAttemptLimiter(self::cache()),
            self::session(),
        );
    }

    /**
     * Membuat layanan menu navigasi sesuai role pengguna.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return NavigationService layanan penyusun menu
     */
    public static function navigation(bool $getShared = true): NavigationService
    {
        if ($getShared) {
            return static::getSharedInstance('navigation');
        }

        return new NavigationService();
    }

    /**
     * Membuat layanan angka kartu dashboard.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return DashboardService layanan agregasi device, PIN, antrian, dan kehadiran
     */
    public static function dashboardService(bool $getShared = true): DashboardService
    {
        if ($getShared) {
            return static::getSharedInstance('dashboardService');
        }

        $connection = db_connect();

        return new DashboardService(
            new DashboardRepository($connection),
            new PinMappingRepository($connection),
            new CalculationQueueRepository($connection),
            new DevicePresence(),
        );
    }

    /**
     * Membuat layanan endpoint ADMS.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return AdmsService layanan pemroses request mesin absensi
     */
    public static function admsService(bool $getShared = true): AdmsService
    {
        if ($getShared) {
            return static::getSharedInstance('admsService');
        }

        $connection = db_connect();

        return new AdmsService(
            new AdmsRepository($connection),
            new AdmsParser(),
            new AdmsResponseBuilder(),
            self::calculationService(),
            self::deviceUserService(),
        );
    }

    /**
     * Membuat layanan penerimaan data pengguna mesin (`USERINFO`).
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return DeviceUserService layanan parsing dan penyimpanan pengguna mesin
     */
    public static function deviceUserService(bool $getShared = true): DeviceUserService
    {
        if ($getShared) {
            return static::getSharedInstance('deviceUserService');
        }

        $connection = db_connect();

        return new DeviceUserService(
            new DeviceUserParser(),
            new DeviceUserRepository($connection),
            new AdmsRepository($connection),
            new EmployeeRepository($connection),
            self::employeeService(),
            self::pinMappingService(),
        );
    }

    /**
     * Membuat layanan pemeliharaan data ADMS.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return AdmsMaintenanceService layanan pembersihan log request ADMS
     */
    public static function admsMaintenanceService(bool $getShared = true): AdmsMaintenanceService
    {
        if ($getShared) {
            return static::getSharedInstance('admsMaintenanceService');
        }

        return new AdmsMaintenanceService(
            new AdmsRepository(db_connect()),
            config(Adms::class),
        );
    }

    /**
     * Membuat layanan manajemen device untuk halaman admin.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return DeviceService layanan daftar, detail, dan antrian perintah device
     */
    public static function deviceService(bool $getShared = true): DeviceService
    {
        if ($getShared) {
            return static::getSharedInstance('deviceService');
        }

        $connection = db_connect();

        return new DeviceService(
            new DeviceRepository($connection),
            self::calculationService(),
            new DevicePresence(),
        );
    }

    /**
     * Membuat layanan laporan Raw Data satu tanggal.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return RawReportService layanan filter dan paginasi log tap mentah
     */
    public static function rawReportService(bool $getShared = true): RawReportService
    {
        if ($getShared) {
            return static::getSharedInstance('rawReportService');
        }

        $connection = db_connect();

        return new RawReportService(
            new RawLogRepository($connection),
            new DeviceRepository($connection),
            new DeviceUserRepository($connection),
        );
    }

    /**
     * Membuat layanan laporan kehadiran harian per periode.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return AttendanceReportService layanan filter dan kolom Keterangan laporan
     */
    public static function attendanceReportService(bool $getShared = true): AttendanceReportService
    {
        if ($getShared) {
            return static::getSharedInstance('attendanceReportService');
        }

        $connection = db_connect();

        return new AttendanceReportService(
            new AttendanceReportRepository($connection),
            new EmployeeRepository($connection),
            new DepartmentRepository($connection),
        );
    }

    /**
     * Membuat layanan laporan rekap payroll per pegawai dan departemen.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return SummaryReportService layanan agregasi Summary Report
     */
    public static function summaryReportService(bool $getShared = true): SummaryReportService
    {
        if ($getShared) {
            return static::getSharedInstance('summaryReportService');
        }

        $connection = db_connect();

        return new SummaryReportService(
            new SummaryReportRepository($connection),
            new DepartmentRepository($connection),
        );
    }

    /**
     * Membuat layanan pemetaan PIN mesin ke pegawai.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return PinMappingService layanan daftar PIN dan pemetaan log lama
     */
    public static function pinMappingService(bool $getShared = true): PinMappingService
    {
        if ($getShared) {
            return static::getSharedInstance('pinMappingService');
        }

        $connection = db_connect();

        return new PinMappingService(
            new PinMappingRepository($connection),
            self::calculationService(),
            new DeviceUserRepository($connection),
        );
    }

    /**
     * Membuat helper pencatatan jejak audit.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return AuditService helper create/update/delete dan aksi khusus audit
     */
    public static function auditService(bool $getShared = true): AuditService
    {
        if ($getShared) {
            return static::getSharedInstance('auditService');
        }

        return new AuditService(new AuditLogRepository(db_connect()));
    }

    /**
     * Membuat layanan master departemen.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return DepartmentService layanan daftar, simpan, dan hapus departemen
     */
    public static function departmentService(bool $getShared = true): DepartmentService
    {
        if ($getShared) {
            return static::getSharedInstance('departmentService');
        }

        return new DepartmentService(
            new DepartmentRepository(db_connect()),
            self::auditService(),
        );
    }

    /**
     * Membuat layanan manajemen akun pengguna.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return UserService layanan daftar, simpan, dan status akun
     */
    public static function userService(bool $getShared = true): UserService
    {
        if ($getShared) {
            return static::getSharedInstance('userService');
        }

        $connection = db_connect();

        return new UserService(
            new UserRepository($connection),
            new DepartmentRepository($connection),
            self::auditService(),
        );
    }

    /**
     * Membuat layanan master pegawai dan impor CSV.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return EmployeeService layanan daftar, simpan, status, dan impor pegawai
     */
    public static function employeeService(bool $getShared = true): EmployeeService
    {
        if ($getShared) {
            return static::getSharedInstance('employeeService');
        }

        return new EmployeeService(
            new EmployeeRepository(db_connect()),
            self::auditService(),
            self::employeeNameSyncService(),
        );
    }

    /**
     * Membuat layanan sinkronisasi nama pegawai ke mesin absensi.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return EmployeeNameSyncService layanan antrian DATA UPDATE USERINFO
     */
    public static function employeeNameSyncService(bool $getShared = true): EmployeeNameSyncService
    {
        if ($getShared) {
            return static::getSharedInstance('employeeNameSyncService');
        }

        $connection = db_connect();

        return new EmployeeNameSyncService(
            new DeviceRepository($connection),
            new DeviceUserRepository($connection),
            new SettingRepository($connection),
        );
    }

    /**
     * Membuat layanan kalender libur dan pemicu hitung ulang.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return HolidayService layanan daftar, simpan, hapus, dan antrian libur
     */
    public static function holidayService(bool $getShared = true): HolidayService
    {
        if ($getShared) {
            return static::getSharedInstance('holidayService');
        }

        $connection = db_connect();

        return new HolidayService(
            new HolidayRepository($connection),
            self::calculationService(),
            self::auditService(),
        );
    }

    /**
     * Membuat layanan shift kerja dan pemicu hitung ulang.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return ShiftService layanan daftar, simpan, status, dan hapus shift
     */
    public static function shiftService(bool $getShared = true): ShiftService
    {
        if ($getShared) {
            return static::getSharedInstance('shiftService');
        }

        $connection = db_connect();

        return new ShiftService(
            new ShiftRepository($connection),
            self::calculationService(),
            self::auditService(),
        );
    }

    /**
     * Membuat layanan master jenis exception.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return ExceptionTypeService layanan daftar, simpan, status, dan hapus jenis
     */
    public static function exceptionTypeService(bool $getShared = true): ExceptionTypeService
    {
        if ($getShared) {
            return static::getSharedInstance('exceptionTypeService');
        }

        return new ExceptionTypeService(
            new ExceptionTypeRepository(db_connect()),
            self::auditService(),
        );
    }

    /**
     * Membuat layanan pengajuan exception dan pemicu hitung ulang.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return EmployeeExceptionService layanan daftar, simpan, approval, dan hapus pengajuan
     */
    public static function employeeExceptionService(bool $getShared = true): EmployeeExceptionService
    {
        if ($getShared) {
            return static::getSharedInstance('employeeExceptionService');
        }

        $connection = db_connect();

        return new EmployeeExceptionService(
            new EmployeeExceptionRepository($connection),
            self::calculationService(),
        );
    }

    /**
     * Membuat layanan jadwal manual dan pemicu hitung ulang.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return ScheduleService layanan grid bulanan dan penugasan shift
     */
    public static function scheduleService(bool $getShared = true): ScheduleService
    {
        if ($getShared) {
            return static::getSharedInstance('scheduleService');
        }

        $connection = db_connect();

        return new ScheduleService(
            $connection,
            new ScheduleRepository($connection),
            self::calculationService(),
            new HolidayRepository($connection),
            new AttendanceDailyRepository($connection),
        );
    }

    /**
     * Membuat layanan CRUD pola jadwal mingguan/rotasi.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return SchedulePatternService layanan daftar, simpan, dan hapus pola
     */
    public static function schedulePatternService(bool $getShared = true): SchedulePatternService
    {
        if ($getShared) {
            return static::getSharedInstance('schedulePatternService');
        }

        return new SchedulePatternService(
            new SchedulePatternRepository(db_connect()),
            self::auditService(),
        );
    }

    /**
     * Membuat generator jadwal dari pola beserta pemicu hitung ulang.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return ScheduleGenerator generator jadwal `source = pattern`
     */
    public static function scheduleGenerator(bool $getShared = true): ScheduleGenerator
    {
        if ($getShared) {
            return static::getSharedInstance('scheduleGenerator');
        }

        $connection = db_connect();

        return new ScheduleGenerator(
            new SchedulePatternRepository($connection),
            new ScheduleRepository($connection),
            self::calculationService(),
        );
    }

    /**
     * Membuat akses data pengaturan aplikasi.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return SettingRepository repository tabel `settings`
     */
    public static function settingRepository(bool $getShared = true): SettingRepository
    {
        if ($getShared) {
            return static::getSharedInstance('settingRepository');
        }

        return new SettingRepository(db_connect());
    }

    /**
     * Membuat layanan halaman Settings.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return SettingsService layanan baca, validasi, simpan, dan audit pengaturan
     */
    public static function settingsService(bool $getShared = true): SettingsService
    {
        if ($getShared) {
            return static::getSharedInstance('settingsService');
        }

        return new SettingsService(
            new SettingRepository(db_connect()),
            self::auditService(),
        );
    }

    /**
     * Membuat layanan antrian dan eksekusi kalkulasi kehadiran.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return CalculationService pengelola antrian, worker batch, dan pekerjaan malam
     */
    public static function calculationService(bool $getShared = true): CalculationService
    {
        if ($getShared) {
            return static::getSharedInstance('calculationService');
        }

        $connection = db_connect();
        $policy     = self::policyFactory()->create();

        return new CalculationService(
            new CalculationQueueRepository($connection),
            self::dayContextBuilder(),
            new AttendanceCalculator($policy),
            new AttendanceDailyRepository($connection),
            new AdmsRepository($connection),
            new CalculationRunRepository($connection),
            new EmployeeRepository($connection),
            $connection,
        );
    }

    /**
     * Membuat layanan halaman Calculate, override manual, dan kunci periode.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return CalculateService layanan data halaman, koreksi, dan penguncian payroll
     */
    public static function calculateService(bool $getShared = true): CalculateService
    {
        if ($getShared) {
            return static::getSharedInstance('calculateService');
        }

        $connection = db_connect();

        return new CalculateService(
            new EmployeeRepository($connection),
            new DepartmentRepository($connection),
            new AttendanceDailyRepository($connection),
            new CalculationQueueRepository($connection),
            new CalculationRunRepository($connection),
            new PayrollPeriodRepository($connection),
            self::auditService(),
            self::calculationService(),
            $connection,
        );
    }

    /**
     * Membuat perakit konteks harian untuk kalkulasi kehadiran.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return DayContextBuilder perakit `DayContext` dari jadwal, libur, exception, dan tap
     */
    public static function dayContextBuilder(bool $getShared = true): DayContextBuilder
    {
        if ($getShared) {
            return static::getSharedInstance('dayContextBuilder');
        }

        $connection = db_connect();
        $policy     = self::policyFactory()->create();

        return new DayContextBuilder(
            new EmployeeRepository($connection),
            new ScheduleRepository($connection),
            new HolidayRepository($connection),
            new EmployeeExceptionRepository($connection),
            new AdmsRepository($connection),
            new PunchResolver($policy),
        );
    }

    /**
     * Membuat pabrik kebijakan kalkulasi dari tabel `settings`.
     *
     * @param bool $getShared true untuk memakai instance bersama
     *
     * @return PolicyFactory pabrik `Policy` dengan nilai bawaan PRD
     */
    public static function policyFactory(bool $getShared = true): PolicyFactory
    {
        if ($getShared) {
            return static::getSharedInstance('policyFactory');
        }

        return new PolicyFactory(new SettingRepository(db_connect()));
    }
}
