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

$routes->get('login', 'AuthController::showLogin');
$routes->post('login', 'AuthController::login');

$routes->post('logout', 'AuthController::logout', ['filter' => 'auth']);
$routes->get('change-password', 'AuthController::showChangePassword', ['filter' => 'auth']);
$routes->post('change-password', 'AuthController::changePassword', ['filter' => 'auth']);

$routes->group('', ['filter' => 'auth'], static function (RouteCollection $routes): void {
    $routes->get('/', 'Home::index');
});
