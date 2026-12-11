<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Attendance\LateMode;
use Config\Services;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * Menguji `PolicyFactory` membaca nilai dari tabel `settings` (T-016).
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6.
 *
 * @internal
 */
final class PolicyFactoryDatabaseTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Waktu penulisan data uji. */
    private const NOW = '2026-12-11 00:00:00';

    /**
     * Memastikan nilai tersimpan dipakai dan kunci yang tidak ada memakai default.
     */
    public function testCreatesPolicyFromSettingsTable(): void
    {
        $this->db->table('settings')->insertBatch([
            [
                'setting_key'   => 'late_mode',
                'setting_value' => 'excess_only',
                'description'   => null,
                'updated_at'    => self::NOW,
            ],
            [
                'setting_key'   => 'punch_dedupe_minutes',
                'setting_value' => '7',
                'description'   => null,
                'updated_at'    => self::NOW,
            ],
        ]);

        $policy = Services::policyFactory()->create();

        $this->assertSame(LateMode::ExcessOnly, $policy->lateMode);
        $this->assertSame(7, $policy->punchDedupeMinutes);
        $this->assertSame(120, $policy->alphaGraceMinutes);
        $this->assertSame(30, $policy->offDayOvertimeMinMinutes);
    }
}
