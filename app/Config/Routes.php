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
$routes->get('login', 'AuthController::showLogin');
$routes->post('login', 'AuthController::login');

$routes->post('logout', 'AuthController::logout', ['filter' => 'auth']);
$routes->get('change-password', 'AuthController::showChangePassword', ['filter' => 'auth']);
$routes->post('change-password', 'AuthController::changePassword', ['filter' => 'auth']);

$routes->group('', ['filter' => 'auth'], static function (RouteCollection $routes): void {
    $routes->get('/', 'Home::index');
});
