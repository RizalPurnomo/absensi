<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\Api\ApiResponder;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Menguji format envelope JSON untuk respons API (T-043).
 *
 * @internal
 */
final class ApiResponderTest extends CIUnitTestCase
{
    /**
     * Memastikan respons sukses memuat `data`, `meta`, dan Content-Type JSON.
     */
    public function testSuccessEnvelopeContainsDataAndMeta(): void
    {
        $response = (new ApiResponder())->success(['client_code' => 'kepegawaian'], ['total' => 1], 201);

        self::assertSame(201, $response->getStatusCode());
        self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['data' => ['client_code' => 'kepegawaian'], 'meta' => ['total' => 1]],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * Memastikan respons error memuat kode, pesan, dan detail validasi tanpa escape Unicode.
     */
    public function testErrorEnvelopeContainsCodeMessageAndDetails(): void
    {
        $response = (new ApiResponder())->error(422, 'VALIDATION_ERROR', 'Parameter § tidak sah.', [
            'start_date' => 'Format Y-m-d wajib.',
        ]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('§', (string) $response->getBody());
        self::assertSame(
            [
                'error' => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => 'Parameter § tidak sah.',
                    'details' => ['start_date' => 'Format Y-m-d wajib.'],
                ],
            ],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * Memastikan detail kosong tidak ditampilkan pada envelope error.
     */
    public function testErrorWithoutDetailsOmitsDetailsKey(): void
    {
        $response = (new ApiResponder())->error(401, 'INVALID_API_TOKEN', 'Token API tidak sah.');

        self::assertSame(
            ['error' => ['code' => 'INVALID_API_TOKEN', 'message' => 'Token API tidak sah.']],
            json_decode((string) $response->getBody(), true),
        );
    }
}
