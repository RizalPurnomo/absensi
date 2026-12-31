<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/**
 * Daftar route aplikasi.
 *
 * Route web dilindungi AuthFilter; pembatasan role ditambahkan per grup route
 * memakai RoleFilter sesuai docs/UI_REPORTS.md §7.1.
 *
 * @var RouteCollection $routes
 */
/**
 * Endpoint mesin absensi. Tidak memakai login dan CSRF (ADMS_PROTOCOL §5.2),
 * tetapi dilindungi AdmsDeviceFilter (IP, serial number, dan rate limit).
 */
$routes->group('iclock', ['filter' => 'adms'], static function (RouteCollection $routes): void {
    $routes->get('cdata', 'Adms\IclockController::cdata');
    $routes->post('cdata', 'Adms\IclockController::cdata');
    $routes->get('getrequest', 'Adms\IclockController::getRequest');
    $routes->post('devicecmd', 'Adms\IclockController::deviceCmd');
});

/**
 * API integrasi eksternal (T-043 fondasi; T-044 baca laporan; T-045 terima cuti).
 *
 * Tidak memakai login/CSRF; seluruh route dilindungi `apiauth` dengan token
 * Bearer, allowlist IP, scope, dan rate limit (docs/API.md bagian 1). Scope
 * dinyatakan dengan titik pengganti titik dua karena CI4 memotong argumen filter
 * pada titik dua pertama, misalnya `apiauth:attendance.read`.
 */
$routes->group('api/v1', static function (RouteCollection $routes): void {
    $routes->add('me', 'Api\ClientController::me', ['filter' => 'apiauth']);
    $routes->add('employees', 'Api\ReadController::employees', ['filter' => 'apiauth:attendance.read']);
    $routes->add('attendance/report', 'Api\ReadController::attendanceReport', ['filter' => 'apiauth:attendance.read']);
    $routes->add('raw-data', 'Api\ReadController::rawData', ['filter' => 'apiauth:attendance.read']);
    $routes->add('leaves', 'Api\LeavesController::create', ['filter' => 'apiauth:leaves.write']);
    $routes->add('leaves/cancel', 'Api\LeavesController::cancel', ['filter' => 'apiauth:leaves.write']);
});

$routes->get('login', 'AuthController::showLogin');
$routes->post('login', 'AuthController::login');

$routes->post('logout', 'AuthController::logout', ['filter' => 'auth']);
$routes->get('change-password', 'AuthController::showChangePassword', ['filter' => 'auth']);
$routes->post('change-password', 'AuthController::changePassword', ['filter' => 'auth']);

$routes->group('', ['filter' => 'auth'], static function (RouteCollection $routes): void {
    $routes->get('/', 'Home::index');
});

/**
 * Master departemen untuk admin dan HR (UI_REPORTS §7.1).
 */
$routes->group('departments', ['filter' => ['auth', 'role:admin,hr']], static function (RouteCollection $routes): void {
    $routes->get('/', 'Master\DepartmentController::index');
    $routes->get('new', 'Master\DepartmentController::new');
    $routes->post('/', 'Master\DepartmentController::create');
    $routes->get('(:num)/edit', 'Master\DepartmentController::edit/$1');
    $routes->post('(:num)', 'Master\DepartmentController::update/$1');
    $routes->post('(:num)/delete', 'Master\DepartmentController::delete/$1');
});

/**
 * Master pegawai untuk admin dan HR (UI_REPORTS §7.1).
 */
$routes->group('employees', ['filter' => ['auth', 'role:admin,hr']], static function (RouteCollection $routes): void {
    $routes->get('/', 'Master\EmployeeController::index');
    $routes->get('new', 'Master\EmployeeController::new');
    $routes->post('/', 'Master\EmployeeController::create');
    $routes->get('import', 'Master\EmployeeController::importForm');
    $routes->post('import', 'Master\EmployeeController::import');
    $routes->get('(:num)/edit', 'Master\EmployeeController::edit/$1');
    $routes->post('(:num)', 'Master\EmployeeController::update/$1');
    $routes->post('(:num)/deactivate', 'Master\EmployeeController::deactivate/$1');
    $routes->post('(:num)/activate', 'Master\EmployeeController::activate/$1');
});

/**
 * Kalender libur untuk admin dan HR (UI_REPORTS §7.1).
 */
$routes->group('holidays', ['filter' => ['auth', 'role:admin,hr']], static function (RouteCollection $routes): void {
    $routes->get('/', 'Master\HolidayController::index');
    $routes->get('new', 'Master\HolidayController::new');
    $routes->post('/', 'Master\HolidayController::create');
    $routes->get('(:num)/edit', 'Master\HolidayController::edit/$1');
    $routes->post('(:num)', 'Master\HolidayController::update/$1');
    $routes->post('(:num)/delete', 'Master\HolidayController::delete/$1');
});

/**
 * Shift kerja untuk admin dan HR (UI_REPORTS §7.1).
 */
$routes->group('shifts', ['filter' => ['auth', 'role:admin,hr']], static function (RouteCollection $routes): void {
    $routes->get('/', 'Master\ShiftController::index');
    $routes->get('new', 'Master\ShiftController::new');
    $routes->post('/', 'Master\ShiftController::create');
    $routes->get('(:num)/edit', 'Master\ShiftController::edit/$1');
    $routes->post('(:num)', 'Master\ShiftController::update/$1');
    $routes->post('(:num)/delete', 'Master\ShiftController::delete/$1');
    $routes->post('(:num)/deactivate', 'Master\ShiftController::deactivate/$1');
    $routes->post('(:num)/activate', 'Master\ShiftController::activate/$1');
});

/**
 * Manajemen device hanya untuk admin (UI_REPORTS §7.1).
 */
/**
 * Master jenis exception untuk admin dan HR (UI_REPORTS §7.1).
 *
 * Diletakkan sebagai sub-path halaman exception agar pengelolaan jenis tetap
 * berada dalam satu area menu.
 */
$routes->group('exceptions/types', ['filter' => ['auth', 'role:admin,hr']], static function (RouteCollection $routes): void {
    $routes->get('/', 'Master\ExceptionTypeController::index');
    $routes->get('new', 'Master\ExceptionTypeController::new');
    $routes->post('/', 'Master\ExceptionTypeController::create');
    $routes->get('(:num)/edit', 'Master\ExceptionTypeController::edit/$1');
    $routes->post('(:num)', 'Master\ExceptionTypeController::update/$1');
    $routes->post('(:num)/delete', 'Master\ExceptionTypeController::delete/$1');
    $routes->post('(:num)/deactivate', 'Master\ExceptionTypeController::deactivate/$1');
    $routes->post('(:num)/activate', 'Master\ExceptionTypeController::activate/$1');
});

/**
 * Pengajuan dan approval exception untuk admin, HR, dan supervisor departemen
 * sendiri (UI_REPORTS §7.1).
 */
$routes->group('exceptions', ['filter' => ['auth', 'role:admin,hr,supervisor']], static function (RouteCollection $routes): void {
    $routes->get('/', 'ExceptionController::index');
    $routes->get('new', 'ExceptionController::new');
    $routes->post('/', 'ExceptionController::create');
    $routes->get('(:num)/edit', 'ExceptionController::edit/$1');
    $routes->post('(:num)', 'ExceptionController::update/$1');
    $routes->post('(:num)/approve', 'ExceptionController::approve/$1');
    $routes->post('(:num)/reject', 'ExceptionController::reject/$1');
    $routes->post('(:num)/delete', 'ExceptionController::delete/$1');
});

/**
 * Jadwal manual untuk admin, HR, dan supervisor (supervisor hanya melihat
 * departemennya sendiri). Penyimpanan hanya untuk admin dan HR.
 */
$routes->group('schedules', ['filter' => ['auth', 'role:admin,hr,supervisor']], static function (RouteCollection $routes): void {
    $routes->get('/', 'ScheduleController::index');
});

$routes->group('schedules', ['filter' => ['auth', 'role:admin,hr']], static function (RouteCollection $routes): void {
    $routes->post('/', 'ScheduleController::assign');
    $routes->post('paint', 'ScheduleController::paint');
    $routes->post('apply-defaults', 'ScheduleController::applyDefaults');
    $routes->get('template', 'ScheduleController::template');
    $routes->post('import', 'ScheduleController::import');
    $routes->post('generate', 'ScheduleController::generate');
});

/**
 * Pola jadwal mingguan/rotasi untuk admin dan HR. Diletakkan sebagai sub-path
 * halaman Schedule agar pengelolaan tetap berada dalam satu area menu.
 */
$routes->group('schedules/patterns', ['filter' => ['auth', 'role:admin,hr']], static function (RouteCollection $routes): void {
    $routes->get('/', 'SchedulePatternController::index');
    $routes->get('new', 'SchedulePatternController::new');
    $routes->post('/', 'SchedulePatternController::create');
    $routes->get('(:num)/edit', 'SchedulePatternController::edit/$1');
    $routes->post('(:num)', 'SchedulePatternController::update/$1');
    $routes->post('(:num)/delete', 'SchedulePatternController::delete/$1');
});

/**
 * Halaman Calculate untuk admin dan HR (UI_REPORTS §7.1/§7.3).
 *
 * Hitung ulang, override manual, dan kunci periode tersedia untuk keduanya;
 * membuka kunci hanya untuk admin sehingga route-nya dipisah.
 */
$routes->group('calculate', ['filter' => ['auth', 'role:admin,hr']], static function (RouteCollection $routes): void {
    $routes->get('/', 'CalculateController::index');
    $routes->post('enqueue', 'CalculateController::enqueue');
    $routes->post('process', 'CalculateController::process');
    $routes->post('override', 'CalculateController::override');
    $routes->post('lock', 'CalculateController::lock');
});

$routes->post('calculate/unlock/(:num)', 'CalculateController::unlock/$1', ['filter' => ['auth', 'role:admin']]);

/**
 * Laporan Raw Data untuk admin dan HR (UI_REPORTS bagian 7.1/7.4).
 */
$routes->group('reports/raw', ['filter' => ['auth', 'role:admin,hr']], static function (RouteCollection $routes): void {
    $routes->get('/', 'Report\RawDataController::index');
    $routes->get('export', 'Report\RawDataController::export');
});

/**
 * Laporan Attendance untuk admin, HR, dan supervisor departemennya sendiri
 * (UI_REPORTS bagian 7.1/7.4).
 */
$routes->group(
    'reports/attendance',
    ['filter' => ['auth', 'role:admin,hr,supervisor']],
    static function (RouteCollection $routes): void {
        $routes->get('/', 'Report\AttendanceReportController::index');
        $routes->get('export', 'Report\AttendanceReportController::export');
    },
);

/**
 * Laporan Summary payroll untuk admin, HR, dan supervisor departemennya sendiri
 * (UI_REPORTS bagian 7.1/7.4).
 */
$routes->group(
    'reports/summary',
    ['filter' => ['auth', 'role:admin,hr,supervisor']],
    static function (RouteCollection $routes): void {
        $routes->get('/', 'Report\SummaryReportController::index');
        $routes->get('export', 'Report\SummaryReportController::export');
    },
);

/**
 * Pengaturan aplikasi hanya untuk admin (UI_REPORTS bagian 7.1).
 */
$routes->group('settings', ['filter' => ['auth', 'role:admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'SettingsController::index');
    $routes->post('/', 'SettingsController::update');
});

/**
 * Manajemen akun pengguna hanya untuk admin (UI_REPORTS §7.1).
 */
$routes->group('users', ['filter' => ['auth', 'role:admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'UserController::index');
    $routes->get('new', 'UserController::new');
    $routes->post('/', 'UserController::create');
    $routes->get('(:num)/edit', 'UserController::edit/$1');
    $routes->post('(:num)', 'UserController::update/$1');
    $routes->post('(:num)/deactivate', 'UserController::deactivate/$1');
    $routes->post('(:num)/activate', 'UserController::activate/$1');
});

$routes->group('devices', ['filter' => ['auth', 'role:admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'DeviceController::index');
    $routes->get('unmapped-pins', 'PinMappingController::index');
    $routes->post('unmapped-pins/map', 'PinMappingController::map');
    $routes->get('users', 'DeviceUserController::index');
    $routes->get('users/(:num)/create-employee', 'DeviceUserController::createEmployeeForm/$1');
    $routes->post('users/(:num)/create-employee', 'DeviceUserController::createEmployee/$1');
    $routes->post('users/(:num)/link', 'DeviceUserController::link/$1');
    $routes->post('users/(:num)/push-name', 'DeviceUserController::pushName/$1');
    $routes->post('users/push-all', 'DeviceUserController::pushAll');
    $routes->get('(:num)', 'DeviceController::show/$1');
    $routes->post('(:num)/activate', 'DeviceController::activate/$1');
    $routes->post('(:num)/deactivate', 'DeviceController::deactivate/$1');
    $routes->post('(:num)/reboot', 'DeviceController::reboot/$1');
    $routes->post('(:num)/pull-logs', 'DeviceController::pullLogs/$1');
    $routes->post('(:num)/pull-users', 'DeviceController::pullUsers/$1');
});
