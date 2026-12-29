<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\ApiClientRepository;
use App\Services\ApiAuthService;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use Config\Services;

/**
 * Menguji fondasi autentikasi API (T-043): token, scope, IP, rate limit, dan CSRF.
 *
 * @internal
 */
final class ApiAuthTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    /**
     * Namespace migration aplikasi; bawaan CIUnitTestCase adalah Tests\Support.
     *
     * @var string
     */
    protected $namespace = 'App';

    /** Token uji untuk klien kepegawaian (64 karakter heksadesimal). */
    private const TOKEN_READ = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** Token uji untuk klien ecuti. */
    private const TOKEN_LEAVES = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** Token uji untuk klien nonaktif. */
    private const TOKEN_INACTIVE = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    /** Token uji untuk klien dengan batas rate limit rendah. */
    private const TOKEN_LIMITED = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    /** Waktu acuan data uji. */
    private const NOW = '2026-12-28 00:00:00';

    /** Nilai asli REMOTE_ADDR sebelum diubah oleh pengujian. */
    private ?string $originalRemoteAddr = null;

    /**
     * Menyiapkan cache bersih dan data klien API untuk setiap pengujian.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $original = service('superglobals')->server('REMOTE_ADDR');
        $this->originalRemoteAddr = is_string($original) ? $original : null;

        Services::injectMock('cache', new MockCache());
        Services::injectMock('apiAuthService', new ApiAuthService(new ApiClientRepository($this->db), Services::cache()));
        service('superglobals')->setServer('REMOTE_ADDR', '192.0.2.10');

        $this->db->table('api_clients')->insertBatch([
            $this->clientRow(1, 'kepegawaian', 'Aplikasi Kepegawaian', self::TOKEN_READ, 'attendance:read', null, 60, 1),
            $this->clientRow(2, 'ecuti', 'Aplikasi Ecuti', self::TOKEN_LEAVES, 'leaves:write', '203.0.113.0/24', 60, 1),
            $this->clientRow(3, 'nonaktif', 'Klien Nonaktif', self::TOKEN_INACTIVE, 'attendance:read', null, 60, 0),
            $this->clientRow(4, 'batas', 'Klien Batas', self::TOKEN_LIMITED, 'attendance:read', null, 2, 1),
        ]);
    }

    /**
     * Mengembalikan REMOTE_ADDR asli agar tidak memengaruhi pengujian lain.
     */
    protected function tearDown(): void
    {
        $superglobals = service('superglobals');

        if ($this->originalRemoteAddr === null) {
            $superglobals->unsetServer('REMOTE_ADDR');
        } else {
            $superglobals->setServer('REMOTE_ADDR', $this->originalRemoteAddr);
        }

        parent::tearDown();
    }

    /**
     * Memastikan request tanpa token ditolak 401 dalam format JSON.
     */
    public function testRequestWithoutTokenReturnsJson401(): void
    {
        $response = $this->get('api/v1/me')->response();

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('INVALID_API_TOKEN', $this->errorCode($response->getBody()));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
    }

    /**
     * Memastikan token yang tidak dikenal ditolak 401.
     */
    public function testUnknownTokenReturns401(): void
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . str_repeat('e', 64)])
            ->get('api/v1/me')
            ->response();

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('INVALID_API_TOKEN', $this->errorCode($response->getBody()));
    }

    /**
     * Memastikan format token yang terlalu pendek ditolak tanpa lookup database.
     */
    public function testMalformedTokenReturns401(): void
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer short'])
            ->get('api/v1/me')
            ->response();

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('INVALID_API_TOKEN', $this->errorCode($response->getBody()));
    }

    /**
     * Memastikan klien nonaktif ditolak 401 walaupun tokennya cocok.
     */
    public function testInactiveClientReturns401(): void
    {
        $response = $this->withHeaders($this->bearer(self::TOKEN_INACTIVE))
            ->get('api/v1/me')
            ->response();

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('INVALID_API_TOKEN', $this->errorCode($response->getBody()));
    }

    /**
     * Memastikan token valid mengembalikan identitas klien tanpa membocorkan hash token.
     */
    public function testValidTokenReturnsClientIdentity(): void
    {
        $response = $this->withHeaders($this->bearer(self::TOKEN_READ))
            ->get('api/v1/me')
            ->response();

        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringNotContainsString(self::TOKEN_READ, $body);
        self::assertStringNotContainsString('token_hash', $body);
        self::assertSame(
            [
                'data' => [
                    'client_code' => 'kepegawaian',
                    'name'        => 'Aplikasi Kepegawaian',
                    'scopes'      => ['attendance:read'],
                ],
            ],
            json_decode($body, true),
        );
    }

    /**
     * Memastikan skema skiz `Bearer` tidak sensitif huruf besar-kecil sesuai RFC 7235.
     */
    public function testBearerSchemeIsCaseInsensitive(): void
    {
        $response = $this->withHeaders(['Authorization' => 'bearer ' . self::TOKEN_READ])
            ->get('api/v1/me')
            ->response();

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * Memastikan endpoint API tidak diblokir CSRF pada request POST.
     */
    public function testApiPostIsNotBlockedByCsrf(): void
    {
        $response = $this->withHeaders($this->bearer(self::TOKEN_READ))
            ->post('api/v1/me')
            ->response();

        self::assertSame(405, $response->getStatusCode());
    }

    /**
     * Memastikan IP di luar allowlist ditolak 403.
     */
    public function testDisallowedIpReturns403(): void
    {
        service('superglobals')->setServer('REMOTE_ADDR', '198.51.100.7');

        $response = $this->withHeaders($this->bearer(self::TOKEN_LEAVES))
            ->get('api/v1/me')
            ->response();

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('IP_NOT_ALLOWED', $this->errorCode($response->getBody()));
    }

    /**
     * Memastikan IP dalam CIDR allowlist diizinkan.
     */
    public function testCidrAllowlistAllowsMatchingIp(): void
    {
        service('superglobals')->setServer('REMOTE_ADDR', '203.0.113.25');

        $response = $this->withHeaders($this->bearer(self::TOKEN_LEAVES))
            ->get('api/v1/me')
            ->response();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ecuti', json_decode((string) $response->getBody(), true)['data']['client_code']);
    }

    /**
     * Memastikan scope yang kurang ditolak 403 sebelum controller dipanggil.
     */
    public function testInsufficientScopeReturns403(): void
    {
        $this->withHeaders($this->bearer(self::TOKEN_LEAVES))->get('api/v1/me');

        $result = Services::apiAuthService()->authenticate(Services::request(), 'attendance:read');

        self::assertFalse($result->isAuthenticated);
        self::assertSame(403, $result->statusCode);
        self::assertSame('INSUFFICIENT_SCOPE', $result->errorCode);
    }

    /**
     * Memastikan request ke-3 melewati batas 2 request/menit ditolak 429.
     */
    public function testRateLimitReturns429(): void
    {
        $headers      = $this->bearer(self::TOKEN_LIMITED);
        $firstStatus  = $this->withHeaders($headers)->get('api/v1/me')->response()->getStatusCode();
        $secondStatus = $this->withHeaders($headers)->get('api/v1/me')->response()->getStatusCode();
        $third        = $this->withHeaders($headers)->get('api/v1/me')->response();

        self::assertSame(200, $firstStatus);
        self::assertSame(200, $secondStatus);
        self::assertSame(429, $third->getStatusCode());
        self::assertSame('RATE_LIMIT_EXCEEDED', $this->errorCode($third->getBody()));
    }

    /**
     * Memastikan kolom `token_hash` unik sehingga dua klien tidak memakai token sama.
     */
    public function testTokenHashIsUnique(): void
    {
        $this->expectException(DatabaseException::class);

        $this->db->table('api_clients')->insert(
            $this->clientRow(5, 'duplikat', 'Duplikat', self::TOKEN_READ, 'attendance:read', null, 60, 1),
        );
    }

    /**
     * Membentuk array header Authorization untuk token tertentu.
     *
     * @param string $token token API mentah
     *
     * @return array<string, string> header Authorization
     */
    private function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    /**
     * Mengambil kode error dari body JSON respons.
     *
     * @param string $body isi respons JSON
     *
     * @return string|null kode error, atau null bila tidak ada
     */
    private function errorCode(string $body): ?string
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) ? ($decoded['error']['code'] ?? null) : null;
    }

    /**
     * Menyusun satu baris klien API untuk data uji.
     *
     * @param int         $id                  ID klien
     * @param string      $code                kode klien
     * @param string      $name                nama klien
     * @param string      $token               token mentah yang akan di-hash
     * @param string      $scopes              daftar scope dipisah koma
     * @param string|null $allowedIps          allowlist IP atau null
     * @param int         $rateLimitPerMinute  batas request per menit
     * @param int         $isActive            status aktif (0/1)
     *
     * @return array<string, mixed> baris tabel `api_clients`
     */
    private function clientRow(
        int $id,
        string $code,
        string $name,
        string $token,
        string $scopes,
        ?string $allowedIps,
        int $rateLimitPerMinute,
        int $isActive,
    ): array {
        return [
            'id'                   => $id,
            'client_code'          => $code,
            'name'                 => $name,
            'token_hash'           => hash('sha256', $token),
            'scopes'               => $scopes,
            'allowed_ips'          => $allowedIps,
            'rate_limit_per_minute' => $rateLimitPerMinute,
            'is_active'            => $isActive,
            'created_at'           => self::NOW,
        ];
    }
}
