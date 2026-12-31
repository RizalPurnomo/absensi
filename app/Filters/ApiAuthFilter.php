<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\Api\ApiResponder;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

/**
 * Melindungi endpoint `/api/v1/*` dengan token API, bukan sesi web dan CSRF.
 *
 * Argumen filter berisi scope yang dibutuhkan route. Karena `Filters::getCleanName()`
 * memotong argumen pada titik dua pertama, titik dua pada scope ditulis sebagai
 * titik, misalnya `apiauth:attendance.read` untuk scope `attendance:read`.
 * Endpoint API dikecualikan dari CSRF sehingga autentikasi ini menjadi pengganti
 * kontrol aksesnya.
 *
 * Aturan bisnis: docs/API.md bagian 1.
 */
final class ApiAuthFilter implements FilterInterface
{
    /**
     * Mengautentikasi request sebelum diteruskan ke controller.
     *
     * @param RequestInterface  $request   request yang sedang diproses
     * @param list<string>|null $arguments scope yang dibutuhkan (titik mewakili titik dua)
     *
     * @return ResponseInterface|null respons JSON penolakan, atau null bila diizinkan
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest) {
            return null;
        }

        $requiredScope = is_array($arguments) && $arguments !== []
            ? str_replace('.', ':', implode(':', $arguments))
            : '';
        $result = Services::apiAuthService()->authenticate($request, $requiredScope);

        if ($result->isAuthenticated) {
            return null;
        }

        return (new ApiResponder())->error(
            $result->statusCode,
            (string) $result->errorCode,
            (string) $result->message,
        );
    }

    /**
     * Tidak ada tindakan setelah request selesai.
     *
     * @param RequestInterface  $request   request yang sedang diproses
     * @param ResponseInterface $response  respons yang dihasilkan
     * @param list<string>|null $arguments argumen filter (tidak dipakai)
     *
     * @return ResponseInterface|null selalu null
     */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
