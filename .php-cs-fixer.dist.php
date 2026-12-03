<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

/**
 * Konfigurasi PHP-CS-Fixer untuk proyek absensi.
 *
 * Standar: PSR-12 ditambah aturan `declare_strict_types` agar setiap file PHP
 * memenuhi AGENTS.md §1.2. Folder `app/Views` dikecualikan karena berisi
 * template HTML/PHP, bukan kelas.
 *
 * Jalankan lewat `composer fix`.
 */
$finder = Finder::create()
    ->in([__DIR__ . '/app', __DIR__ . '/tests'])
    ->exclude('Views')
    ->name('*.php');

return (new Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PSR12'                => true,
        'declare_strict_types'  => true,
    ])
    ->setFinder($finder)
    ->setCacheFile(__DIR__ . '/.php-cs-fixer.cache');
