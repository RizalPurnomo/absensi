<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Api\ApiAuthResult;
use App\Repositories\ApiClientRepository;
use CodeIgniter\Cache\CacheInterface;
use CodeIgniter\HTTP\IncomingRequest;

/**
 * Autentikasi dan otorisasi request API eksternal berbasis token klien.
 *
 * Layer: Service. Memeriksa format token `Bearer`, kecocokan hash SHA-256
 * terhadap `api_clients` aktif, allowlist IP/CIDR, scope, dan rate limit per
 * klien. Klien yang lolos disimpan sementara di instance service agar
 * controller dapat membaca identitas pemanggil tanpa mempercayai header.
 *
 * Aturan bisnis: docs/API.md bagian 1 dan docs/DECISIONS.md T-043.
 */
final class ApiAuthService
{
    /** Awalan header Authorization yang diwajibkan (skema tidak sensitif huruf). */
    private const BEARER_PREFIX = 'Bearer ';

    /** Format token API yang diterima (hex acak 64 karakter dari command). */
    private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{32,128}$/';

    /** Jendela rate limit dalam detik. */
    private const RATE_WINDOW_SECONDS = 60;

    /** Daftar scope yang dikenal aplikasi. */
    public const SUPPORTED_SCOPES = ['attendance:read', 'leaves:write'];

    /**
     * Klien yang berhasil diautentikasi pada request berjalan.
     *
     * @var array<string, mixed>|null baris tabel `api_clients`
     */
    private ?array $authenticatedClient = null;

    /**
     * @param ApiClientRepository $clients akses data klien API
     * @param CacheInterface      $cache   cache untuk rate limit per klien
     */
    public function __construct(
        private readonly ApiClientRepository $clients,
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * Memeriksa kredensial dan wewenang satu request API.
     *
     * @param IncomingRequest $request       request masuk yang memuat header Authorization
     * @param string          $requiredScope scope yang dibutuhkan route, atau kosong bila cukup login API
     *
     * @return ApiAuthResult hasil autentikasi beserta klien atau kode penolakan
     *
     * Contoh: token klien `kepegawaian` + scope `attendance:read` => success.
     */
    public function authenticate(IncomingRequest $request, string $requiredScope = ''): ApiAuthResult
    {
        $this->authenticatedClient = null;

        $token = $this->extractToken($request->getHeaderLine('Authorization'));

        if ($token === null) {
            return ApiAuthResult::failure(401, 'INVALID_API_TOKEN', 'Token API wajib diisi dengan skema Bearer.');
        }

        $client = $this->clients->findActiveByTokenHash(hash('sha256', $token));

        if ($client === null) {
            return ApiAuthResult::failure(401, 'INVALID_API_TOKEN', 'Token API tidak sah atau klien nonaktif.');
        }

        if ($requiredScope !== '' && ! $this->hasScope($client, $requiredScope)) {
            return ApiAuthResult::failure(403, 'INSUFFICIENT_SCOPE', 'Klien tidak memiliki scope yang dibutuhkan.');
        }

        $ipAddress = $request->getIPAddress();
        $allowedIps = is_string($client['allowed_ips'] ?? null) ? $client['allowed_ips'] : null;

        if (! $this->isIpAllowed($ipAddress, $allowedIps)) {
            return ApiAuthResult::failure(403, 'IP_NOT_ALLOWED', 'Alamat IP tidak diizinkan untuk klien ini.');
        }

        $rateLimit = (int) ($client['rate_limit_per_minute'] ?? 0);

        if ($this->isRateLimited((int) $client['id'], $rateLimit)) {
            return ApiAuthResult::failure(429, 'RATE_LIMIT_EXCEEDED', 'Batas request per menit terlampaui.');
        }

        $this->authenticatedClient = $client;

        return ApiAuthResult::success($client);
    }

    /**
     * Mengambil identitas klien yang lolos autentikasi pada request berjalan.
     *
     * @return array<string, mixed>|null baris klien, atau null bila belum terautentikasi
     */
    public function currentClient(): ?array
    {
        return $this->authenticatedClient;
    }

    /**
     * Memvalidasi daftar IP/CIDR yang diizinkan untuk satu klien API.
     *
     * @param string $allowedIps daftar IP/CIDR dipisah koma, `*` untuk semua, atau kosong
     *
     * @return bool true bila seluruh entri berformat sah
     */
    public static function isValidAllowedIps(string $allowedIps): bool
    {
        $entries = array_values(array_filter(
            array_map('trim', explode(',', $allowedIps)),
            static fn (string $item): bool => $item !== '',
        ));

        foreach ($entries as $entry) {
            if ($entry === '*' || filter_var($entry, FILTER_VALIDATE_IP) !== false) {
                continue;
            }

            $parts = explode('/', $entry, 2);

            if (count($parts) !== 2 || ctype_digit($parts[1]) !== true) {
                return false;
            }

            $maxBits = str_contains($parts[0], ':') ? 128 : 32;
            $bits    = (int) $parts[1];

            if (filter_var($parts[0], FILTER_VALIDATE_IP) === false || $bits > $maxBits) {
                return false;
            }
        }

        return true;
    }

    /**
     * Mengurai token dari header `Authorization: Bearer <token>`.
     *
     * @param string $header nilai header Authorization
     *
     * @return string|null token yang berformat sah, atau null bila tidak sah
     */
    private function extractToken(string $header): ?string
    {
        if (stripos($header, self::BEARER_PREFIX) !== 0) {
            return null;
        }

        $token = trim(substr($header, strlen(self::BEARER_PREFIX)));

        return preg_match(self::TOKEN_PATTERN, $token) === 1 ? $token : null;
    }

    /**
     * Memeriksa apakah scope yang dibutuhkan termasuk scope klien.
     *
     * @param array<string, mixed> $client        baris klien API
     * @param string               $requiredScope scope yang dibutuhkan route
     *
     * @return bool true bila scope tersedia
     */
    private function hasScope(array $client, string $requiredScope): bool
    {
        $scopes = array_map('trim', explode(',', (string) ($client['scopes'] ?? '')));

        return in_array($requiredScope, $scopes, true);
    }

    /**
     * Memeriksa alamat IP terhadap daftar IP atau CIDR yang diizinkan.
     *
     * @param string      $ipAddress  alamat IP peminta
     * @param string|null $allowedIps daftar dipisah koma; kosong berarti semua diizinkan
     *
     * @return bool true bila IP diizinkan
     *
     * Contoh: `203.0.113.25` cocok dengan `203.0.113.0/24`.
     */
    private function isIpAllowed(string $ipAddress, ?string $allowedIps): bool
    {
        $allowed = array_values(array_filter(
            array_map('trim', explode(',', $allowedIps ?? '')),
            static fn (string $item): bool => $item !== '',
        ));

        if ($allowed === []) {
            return true;
        }

        foreach ($allowed as $entry) {
            if ($entry === '*' || $entry === $ipAddress || $this->matchesCidr($ipAddress, $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mencocokkan alamat IP terhadap satu notasi CIDR IPv4 atau IPv6.
     *
     * @param string $ip   alamat IP peminta
     * @param string $cidr notasi CIDR, misalnya `203.0.113.0/24`
     *
     * @return bool true bila IP berada di dalam subnet
     */
    private function matchesCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);

        if (count($parts) !== 2 || ctype_digit($parts[1]) !== true) {
            return false;
        }

        $packedIp      = inet_pton($ip);
        $packedSubnet  = inet_pton($parts[0]);
        $bits          = (int) $parts[1];

        if ($packedIp === false || $packedSubnet === false || strlen($packedIp) !== strlen($packedSubnet)) {
            return false;
        }

        $maxBits = strlen($packedIp) * 8;

        if ($bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedSubnet, 0, $fullBytes)) {
            return false;
        }

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedSubnet[$fullBytes]) & $mask);
    }

    /**
     * Memeriksa batas request per menit untuk satu klien.
     *
     * @param int $clientId  ID klien API
     * @param int $maxPerMinute batas request per menit; ≤ 0 mematikan pembatasan
     *
     * @return bool true bila request berikutnya harus ditolak
     */
    private function isRateLimited(int $clientId, int $maxPerMinute): bool
    {
        if ($maxPerMinute <= 0) {
            return false;
        }

        $window = intdiv(time(), self::RATE_WINDOW_SECONDS);
        $key    = 'api_rate_' . $clientId . '_' . $window;
        $count  = (int) ($this->cache->get($key) ?? 0) + 1;

        $this->cache->save($key, $count, self::RATE_WINDOW_SECONDS);

        return $count > $maxPerMinute;
    }
}
