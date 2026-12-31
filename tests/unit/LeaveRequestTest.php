<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Api\ApiValidationException;
use App\Domain\Api\LeaveCancelRequest;
use App\Domain\Api\LeaveRequest;
use App\Domain\EmployeeException\AffectedDates;
use App\Domain\EmployeeException\ExceptionOverlap;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Menguji validasi masukan cuti ecuti dan helper tanggal/tumpang tindih (T-045).
 *
 * Aturan bisnis: docs/API.md bagian 4 dan docs/BUSINESS_RULES.md bagian 5.
 *
 * @internal
 */
final class LeaveRequestTest extends CIUnitTestCase
{
    /**
     * Permintaan lengkap dinormalkan dengan `leave_type` bawaan `CUTI`.
     */
    public function testValidFullDayRequestUsesDefaultLeaveType(): void
    {
        $request = LeaveRequest::fromArray([
            'external_id' => ' ECUTI-2026-001 ',
            'employee_no' => ' E001 ',
            'start_date'  => '2026-12-21',
            'end_date'    => '2026-12-23',
            'reason'      => ' Cuti tahunan ',
        ]);

        self::assertSame('ECUTI-2026-001', $request->externalId);
        self::assertSame('E001', $request->employeeNo);
        self::assertSame('2026-12-21', $request->startDate);
        self::assertSame('2026-12-23', $request->endDate);
        self::assertNull($request->startTime);
        self::assertNull($request->endTime);
        self::assertSame('Cuti tahunan', $request->reason);
        self::assertSame(LeaveRequest::DEFAULT_LEAVE_TYPE, $request->leaveType);
    }

    /**
     * Izin parsial satu hari diterima bila kedua jam terisi dan berurutan.
     */
    public function testValidPartialLeaveIsAccepted(): void
    {
        $request = LeaveRequest::fromArray(array_merge($this->validPayload(), [
            'start_date' => '2026-12-21',
            'end_date'   => '2026-12-21',
            'start_time' => '13:00',
            'end_time'   => '15:00',
        ]));

        self::assertSame('13:00', $request->startTime);
        self::assertSame('15:00', $request->endTime);
    }

    /**
     * Field wajib yang kosong menghasilkan detail error per field.
     */
    public function testMissingRequiredFieldsAreReported(): void
    {
        $this->assertInvalidFields([], ['external_id', 'employee_no', 'start_date', 'end_date', 'reason']);
    }

    /**
     * Format tanggal, jam, batas panjang, dan rentang tanggal divalidasi ketat.
     */
    public function testInvalidFormatsAndLengthsAreReported(): void
    {
        $this->assertInvalidFields(
            array_merge($this->validPayload(), ['start_date' => '2026-02-31']),
            ['start_date'],
        );
        $this->assertInvalidFields(
            array_merge($this->validPayload(), ['end_date' => '2026-12-20']),
            ['end_date'],
        );
        $this->assertInvalidFields(
            array_merge($this->validPayload(), ['external_id' => str_repeat('x', 65)]),
            ['external_id'],
        );
        $this->assertInvalidFields(
            array_merge($this->validPayload(), ['reason' => str_repeat('x', 256)]),
            ['reason'],
        );
    }

    /**
     * Izin parsial wajib satu hari, kedua jam terisi, dan jam akhir lebih besar.
     */
    public function testInvalidPartialLeaveRulesAreReported(): void
    {
        $this->assertInvalidFields(
            array_merge($this->validPayload(), ['start_time' => '13:00']),
            ['end_time'],
        );
        $this->assertInvalidFields(
            array_merge($this->validPayload(), ['end_time' => '15:00']),
            ['start_time'],
        );
        $this->assertInvalidFields(
            array_merge($this->validPayload(), ['start_time' => '25:00', 'end_time' => '15:00']),
            ['start_time'],
        );
        $this->assertInvalidFields(
            array_merge($this->validPayload(), ['start_time' => '15:00', 'end_time' => '13:00']),
            ['end_time'],
        );
        $this->assertInvalidFields(
            array_merge($this->validPayload(), ['start_time' => '13:00', 'end_time' => '15:00']),
            ['end_date'],
        );
    }

    /**
     * Pembatalan membutuhkan `external_id` yang tidak kosong dan maksimal 64 karakter.
     */
    public function testCancelRequestValidation(): void
    {
        $cancel = LeaveCancelRequest::fromArray(['external_id' => ' ECUTI-2026-001 ']);
        self::assertSame('ECUTI-2026-001', $cancel->externalId);

        foreach ([[], ['external_id' => ''], ['external_id' => str_repeat('x', 65)]] as $payload) {
            try {
                LeaveCancelRequest::fromArray($payload);
                self::fail('Harusnya melempar ApiValidationException.');
            } catch (ApiValidationException $exception) {
                self::assertArrayHasKey('external_id', $exception->details);
            }
        }
    }

    /**
     * Penentuan tumpang tindih membedakan exception seharian dan parsial.
     */
    public function testExceptionOverlapRules(): void
    {
        $fullDay = [['start_date' => '2026-12-21', 'end_date' => '2026-12-23', 'start_time' => null, 'end_time' => null]];
        $partial = [['start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'start_time' => '13:00', 'end_time' => '15:00']];

        self::assertTrue(ExceptionOverlap::exists($fullDay, ['start_time' => '13:00', 'end_time' => '14:00']));
        self::assertFalse(ExceptionOverlap::exists([], ['start_time' => null, 'end_time' => null]));
        self::assertTrue(ExceptionOverlap::exists($partial, ['start_time' => '14:00', 'end_time' => '16:00']));
        self::assertFalse(ExceptionOverlap::exists($partial, ['start_time' => '08:00', 'end_time' => '13:00']));
        self::assertFalse(ExceptionOverlap::exists($partial, ['start_time' => '15:00', 'end_time' => '16:00']));
    }

    /**
     * Rentang tanggal inklusif menghasilkan satu pasangan per hari.
     */
    public function testAffectedDatesAreInclusive(): void
    {
        self::assertSame([
            ['employee_id' => 5, 'work_date' => '2026-12-21'],
            ['employee_id' => 5, 'work_date' => '2026-12-22'],
            ['employee_id' => 5, 'work_date' => '2026-12-23'],
        ], AffectedDates::pairs(5, '2026-12-21', '2026-12-23'));
        self::assertSame([], AffectedDates::pairs(5, '2026-13-01', '2026-13-02'));
    }

    /**
     * Menyusun payload sah untuk satu pengajuan cuti seharian.
     *
     * @return array<string, string> payload valid
     */
    private function validPayload(): array
    {
        return [
            'external_id' => 'ECUTI-2026-001',
            'employee_no' => 'E001',
            'start_date'  => '2026-12-21',
            'end_date'    => '2026-12-23',
            'reason'      => 'Cuti tahunan',
        ];
    }

    /**
     * Memastikan payload tidak sah menghasilkan error pada field yang diharapkan.
     *
     * @param array<string, mixed> $payload        payload uji
     * @param list<string>         $expectedFields field yang wajib muncul di detail error
     */
    private function assertInvalidFields(array $payload, array $expectedFields): void
    {
        try {
            LeaveRequest::fromArray($payload);
            self::fail('Harusnya melempar ApiValidationException.');
        } catch (ApiValidationException $exception) {
            foreach ($expectedFields as $field) {
                self::assertArrayHasKey($field, $exception->details);
            }
        }
    }
}
