<?php

declare(strict_types=1);

/**
 * Bootstrap khusus PHPStan.
 *
 * Mendefinisikan konstanta path CodeIgniter 4 yang biasanya dibuat oleh
 * `public/index.php`/`spark`, sehingga analisis statis dapat memahami
 * referensi seperti `APPPATH`, `ROOTPATH`, dan `ENVIRONMENT`.
 * File ini tidak dipakai saat aplikasi berjalan.
 */

$rootPath = __DIR__ . DIRECTORY_SEPARATOR;

defined('ENVIRONMENT') || define('ENVIRONMENT', 'testing');
defined('CI_DEBUG') || define('CI_DEBUG', true);

defined('APPPATH') || define('APPPATH', $rootPath . 'app' . DIRECTORY_SEPARATOR);
defined('ROOTPATH') || define('ROOTPATH', $rootPath);
defined('SYSTEMPATH') || define(
    'SYSTEMPATH',
    $rootPath . 'vendor' . DIRECTORY_SEPARATOR . 'codeigniter4' . DIRECTORY_SEPARATOR
        . 'framework' . DIRECTORY_SEPARATOR . 'system' . DIRECTORY_SEPARATOR,
);
defined('WRITEPATH') || define('WRITEPATH', $rootPath . 'writable' . DIRECTORY_SEPARATOR);
defined('TESTPATH') || define('TESTPATH', $rootPath . 'tests' . DIRECTORY_SEPARATOR);
defined('FCPATH') || define('FCPATH', $rootPath . 'public' . DIRECTORY_SEPARATOR);
defined('SUPPORTPATH') || define('SUPPORTPATH', TESTPATH . '_support' . DIRECTORY_SEPARATOR);
defined('CONFIGPATH') || define('CONFIGPATH', APPPATH . 'Config' . DIRECTORY_SEPARATOR);
defined('PUBLICPATH') || define('PUBLICPATH', FCPATH);
defined('CIPATH') || define(
    'CIPATH',
    $rootPath . 'vendor' . DIRECTORY_SEPARATOR . 'codeigniter4' . DIRECTORY_SEPARATOR . 'framework' . DIRECTORY_SEPARATOR,
);
defined('VENDORPATH') || define('VENDORPATH', $rootPath . 'vendor' . DIRECTORY_SEPARATOR);
defined('COMPOSER_PATH') || define('COMPOSER_PATH', VENDORPATH . 'autoload.php');
defined('APP_NAMESPACE') || define('APP_NAMESPACE', 'App');

require COMPOSER_PATH;
