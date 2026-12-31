<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Domain\Api\ApiNotFoundException;
use App\Domain\Api\ApiValidationException;
use App\Domain\Api\LeaveCancelRequest;
use App\Domain\Api\LeaveRequest;
use CodeIgniter\HTTP\ResponseInterface;
use Config\App;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Endpoint terima dan batalkan cuti dari aplikasi ecuti (T-045).
 *
 * Layer: Controller. Memeriksa metode HTTP, meneruskan body tervalidasi ke
 * `ApiLeaveService`, dan membungkus hasil/error ke envelope JSON standar tanpa
 * memuat aturan bisnis.
 *
 * Aturan bisnis: docs/API.md bagian 4.
 */
final class LeavesController extends BaseApiController
{
    /**
     * Membuat atau memperbarui cuti dari ecuti.
     *
     * @return ResponseInterface respons 201 (baru), 200 (pembaruan), 405, 422, atau 500
     */
    public function create(): ResponseInterface
    {
        return $this->handle(static function (array $raw): array {
            return Services::apiLeaveService()->create(
                LeaveRequest::fromArray($raw),
                self::now(),
            );
        });
    }

    /**
     * Membatalkan cuti dari ecuti berdasarkan `external_id`.
     *
     * @return ResponseInterface respons 200, 404, 405, 422, atau 500
     */
    public function cancel(): ResponseInterface
    {
        return $this->handle(static function (array $raw): array {
            return [
                'statusCode' => 200,
                'data'       => Services::apiLeaveService()->cancel(
                    LeaveCancelRequest::fromArray($raw),
                    self::now(),
                ),
            ];
        });
    }

    /**
     * Membaca body JSON mentah sebagai array asosiatif.
     *
     * Body yang tidak valid diperlakukan sebagai array kosong agar validasi
     * menghasilkan 422 `VALIDATION_ERROR` dengan detail field wajib.
     *
     * @return array<string, mixed> isi body, atau kosong bila bukan JSON objek
     */
    private function body(): array
    {
        $raw = $this->request->getJSON(true);

        return is_array($raw) ? $raw : [];
    }

    /**
     * Menjalankan satu handler tulis dengan pengecekan metode dan konversi error.
     *
     * @param callable(array<string, mixed>): array{statusCode?: int, data: array<string, mixed>} $action handler service
     *
     * @return ResponseInterface respons JSON sukses, 404, 405, 422, atau 500
     */
    private function handle(callable $action): ResponseInterface
    {
        if (strtoupper($this->request->getMethod()) !== 'POST') {
            return $this->responder()->error(405, 'METHOD_NOT_ALLOWED', 'Metode HTTP tidak didukung untuk endpoint ini.');
        }

        $raw = $this->body();

        try {
            $result = $action($raw);
        } catch (ApiValidationException $exception) {
            return $this->responder()->error(422, 'VALIDATION_ERROR', $exception->getMessage(), $exception->details);
        } catch (ApiNotFoundException $exception) {
            return $this->responder()->error(404, 'NOT_FOUND', $exception->getMessage());
        }

        return $this->responder()->success($result['data'], [], $result['statusCode'] ?? 200);
    }

    /**
     * Membuat waktu sekarang pada zona waktu aplikasi.
     *
     * @return DateTimeImmutable waktu aplikasi (`Asia/Jakarta`)
     */
    private static function now(): DateTimeImmutable
    {
        $app = config(App::class);

        return new DateTimeImmutable('now', new DateTimeZone($app->appTimezone));
    }
}
