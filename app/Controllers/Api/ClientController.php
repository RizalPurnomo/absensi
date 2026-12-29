<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

/**
 * Endpoint identitas klien API yang sedang terautentikasi (T-043).
 *
 * Dipakai untuk memverifikasi token dan scope saat integrasi disiapkan, tanpa
 * mengembalikan hash token maupun data sensitif lainnya.
 */
final class ClientController extends BaseApiController
{
    /**
     * Mengembalikan kode, nama, dan daftar scope klien pemanggil.
     */
    public function me(): ResponseInterface
    {
        if (strtoupper($this->request->getMethod()) !== 'GET') {
            return $this->responder()->error(405, 'METHOD_NOT_ALLOWED', 'Metode HTTP tidak didukung untuk endpoint ini.');
        }

        $client = Services::apiAuthService()->currentClient() ?? [];
        $scopes = array_values(array_filter(
            array_map('trim', explode(',', (string) ($client['scopes'] ?? ''))),
            static fn (string $scope): bool => $scope !== '',
        ));

        return $this->responder()->success([
            'client_code' => (string) ($client['client_code'] ?? ''),
            'name'        => (string) ($client['name'] ?? ''),
            'scopes'      => $scopes,
        ]);
    }
}
