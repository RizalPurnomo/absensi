<?php

declare(strict_types=1);

namespace App\Domain\Setting;

/**
 * Jenis kendali input untuk satu pengaturan pada halaman Settings.
 *
 * Layer: Domain. Nilai enum dipakai service dan view untuk memilih kendali
 * form serta aturan validasi yang sesuai, tanpa bergantung pada Bootstrap.
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6 dan docs/TASKS.md T-028.
 */
enum SettingInputType: string
{
    case Select   = 'select';
    case Number   = 'number';
    case Toggle   = 'toggle';
    case Text     = 'text';
    case Timezone = 'timezone';
}
