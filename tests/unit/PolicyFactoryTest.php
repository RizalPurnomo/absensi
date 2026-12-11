<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Attendance\LateMode;
use App\Domain\Attendance\Policy;
use App\Services\PolicyFactory;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Menguji pembentukan `Policy` dari nilai tabel `settings` (T-016).
 *
 * Aturan bisnis: docs/PRD.md bagian 2.6.
 *
 * @internal
 */
final class PolicyFactoryTest extends CIUnitTestCase
{
    /**
     * Memastikan peta kosong menghasilkan seluruh nilai bawaan PRD.
     */
    public function testEmptyValuesUsePrdDefaults(): void
    {
        $policy = PolicyFactory::fromValues([]);
        $default = new Policy();

        $this->assertSame($default->lateMode, $policy->lateMode);
        $this->assertSame($default->alphaGraceMinutes, $policy->alphaGraceMinutes);
        $this->assertSame($default->punchDedupeMinutes, $policy->punchDedupeMinutes);
        $this->assertSame($default->singlePunchAsAbsent, $policy->singlePunchAsAbsent);
        $this->assertSame($default->offDayOvertimeMinMinutes, $policy->offDayOvertimeMinMinutes);
        $this->assertSame($default->offDayOvertimeStepMinutes, $policy->offDayOvertimeStepMinutes);
    }

    /**
     * Memastikan nilai teks yang sah dikonversi ke tipe yang benar.
     */
    public function testValidValuesAreConverted(): void
    {
        $policy = PolicyFactory::fromValues([
            'late_mode'                   => ' Excess_Only ',
            'alpha_grace_minutes'         => '90',
            'punch_dedupe_minutes'        => '10',
            'single_punch_as_absent'      => '1',
            'offday_overtime_min_min'     => '45',
            'offday_overtime_step_min'    => '15',
        ]);

        $this->assertSame(LateMode::ExcessOnly, $policy->lateMode);
        $this->assertSame(90, $policy->alphaGraceMinutes);
        $this->assertSame(10, $policy->punchDedupeMinutes);
        $this->assertTrue($policy->singlePunchAsAbsent);
        $this->assertSame(45, $policy->offDayOvertimeMinMinutes);
        $this->assertSame(15, $policy->offDayOvertimeStepMinutes);
    }

    /**
     * Memastikan nilai tidak dikenal atau negatif kembali ke nilai bawaan.
     */
    public function testInvalidValuesFallBackToDefaults(): void
    {
        $default = new Policy();
        $policy  = PolicyFactory::fromValues([
            'late_mode'                => 'tidak_ada',
            'alpha_grace_minutes'      => 'abc',
            'punch_dedupe_minutes'     => '-5',
            'single_punch_as_absent'   => 'mungkin',
            'offday_overtime_min_min'  => '',
            'offday_overtime_step_min' => null,
        ]);

        $this->assertSame($default->lateMode, $policy->lateMode);
        $this->assertSame($default->alphaGraceMinutes, $policy->alphaGraceMinutes);
        $this->assertSame($default->punchDedupeMinutes, $policy->punchDedupeMinutes);
        $this->assertSame($default->singlePunchAsAbsent, $policy->singlePunchAsAbsent);
        $this->assertSame($default->offDayOvertimeMinMinutes, $policy->offDayOvertimeMinMinutes);
        $this->assertSame($default->offDayOvertimeStepMinutes, $policy->offDayOvertimeStepMinutes);
    }

    /**
     * Memastikan boolean menerima angka dan teks umum, sementara "0" berarti false.
     */
    public function testBooleanParsing(): void
    {
        $this->assertTrue(PolicyFactory::fromValues(['single_punch_as_absent' => 'true'])->singlePunchAsAbsent);
        $this->assertTrue(PolicyFactory::fromValues(['single_punch_as_absent' => 1])->singlePunchAsAbsent);
        $this->assertFalse(PolicyFactory::fromValues(['single_punch_as_absent' => '0'])->singlePunchAsAbsent);
        $this->assertFalse(PolicyFactory::fromValues(['single_punch_as_absent' => 'off'])->singlePunchAsAbsent);
    }
}
