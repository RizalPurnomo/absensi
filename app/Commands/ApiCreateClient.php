<?php

declare(strict_types=1);

namespace App\Commands;

use App\Repositories\ApiClientRepository;
use App\Services\ApiAuthService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\App;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Command `api:create-client` untuk membuat kredensial klien API eksternal.
 *
 * Token acak hanya dicetak satu kali ke terminal; database menyimpan hash
 * SHA-256-nya saja. Layer: Command.
 *
 * Aturan bisnis: docs/API.md bagian 1 dan docs/DEPLOY.md bagian 5.
 */
final class ApiCreateClient extends BaseCommand
{
    /** Grup command pada daftar `php spark list`. */
    protected $group = 'API';

    /** Nama command. */
    protected $name = 'api:create-client';

    /** Deskripsi singkat command. */
    protected $description = 'Membuat klien API baru dan menampilkan token sekali.';

    /** Contoh pemakaian. */
    protected $usage = 'api:create-client <code> <name> <scopes> [allowedIps] [rateLimitPerMinute]';

    /**
     * Membuat klien API, memvalidasi argumen, dan mencetak token sekali.
     *
     * Contoh: `php spark api:create-client kepegawaian "Aplikasi Kepegawaian" attendance:read 10.0.0.0/24 60`.
     *
     * @param array<array-key, string|null> $params argumen posisial dari CLI
     *
     * @return int|null kode keluar 1 bila gagal, null bila berhasil
     */
    public function run(array $params)
    {
        $input = $this->parseArguments(array_values($params));

        if ($input['error'] !== null) {
            CLI::error((string) $input['error']);

            return 1;
        }

        $repository = new ApiClientRepository(db_connect());

        if ($repository->codeExists((string) $input['code'])) {
            CLI::error('Kode klien ' . (string) $input['code'] . ' sudah terdaftar.');

            return 1;
        }

        $token = bin2hex(random_bytes(32));
        $now   = new DateTimeImmutable('now', new DateTimeZone(config(App::class)->appTimezone));

        try {
            $repository->insert([
                'client_code'           => $input['code'],
                'name'                  => $input['name'],
                'token_hash'            => hash('sha256', $token),
                'scopes'                => implode(',', $input['scopes']),
                'allowed_ips'           => $input['allowedIps'],
                'rate_limit_per_minute' => $input['rateLimit'],
                'is_active'             => 1,
                'created_at'            => $now->format('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $exception) {
            log_message('error', 'api:create-client gagal: {message}', ['message' => $exception->getMessage()]);
            CLI::error('Pembuatan klien API gagal: ' . $exception->getMessage());

            return 1;
        }

        CLI::write('Token API (tampil sekali): ' . $token, 'yellow');
        CLI::write('Klien ' . (string) $input['code'] . ' berhasil dibuat. Simpan token di aplikasi klien.', 'green');

        return null;
    }

    /**
     * Memvalidasi argumen posisial command.
     *
     * @param list<string|null> $params argumen posisial
     *
     * @return array{error: string|null, code: string|null, name: string|null, scopes: list<string>, allowedIps: string|null, rateLimit: int}
     */
    private function parseArguments(array $params): array
    {
        $invalid = [
            'error'      => 'Pemakaian: ' . $this->usage,
            'code'       => null,
            'name'       => null,
            'scopes'     => [],
            'allowedIps' => null,
            'rateLimit'  => 60,
        ];

        if (count($params) < 3 || count($params) > 5) {
            return $invalid;
        }

        $code = trim((string) $params[0]);
        $name = trim((string) $params[1]);

        if (preg_match('/^[a-z][a-z0-9_-]{1,39}$/', $code) !== 1) {
            $invalid['error'] = 'Kode klien harus 2–40 karakter huruf kecil, angka, _ atau -.';

            return $invalid;
        }

        if ($name === '' || mb_strlen($name) > 100) {
            $invalid['error'] = 'Nama klien wajib diisi dan maksimal 100 karakter.';

            return $invalid;
        }

        $scopes = $this->parseScopes((string) $params[2]);

        if ($scopes === []) {
            $invalid['error'] = 'Scope tidak dikenal. Gunakan: ' . implode(', ', ApiAuthService::SUPPORTED_SCOPES);

            return $invalid;
        }

        $allowedIps = isset($params[3]) ? trim((string) $params[3]) : '';

        if ($allowedIps !== '' && (! ApiAuthService::isValidAllowedIps($allowedIps) || mb_strlen($allowedIps) > 255)) {
            $invalid['error'] = 'Daftar IP/CIDR tidak sah.';

            return $invalid;
        }

        $rateLimit = $this->parseRateLimit($params[4] ?? null);

        if ($rateLimit === null) {
            $invalid['error'] = 'Batas request per menit harus bilangan bulat 1–65535.';

            return $invalid;
        }

        return [
            'error'      => null,
            'code'       => $code,
            'name'       => $name,
            'scopes'     => $scopes,
            'allowedIps' => $allowedIps === '' ? null : $allowedIps,
            'rateLimit'  => $rateLimit,
        ];
    }

    /**
     * Mengurai dan memvalidasi daftar scope yang dipisah koma.
     *
     * @param string $text daftar scope dipisah koma
     *
     * @return list<string> scope unik yang dikenal, atau kosong bila ada yang tidak dikenal
     */
    private function parseScopes(string $text): array
    {
        $scopes = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $text)),
            static fn (string $item): bool => $item !== '',
        )));

        if ($scopes === []) {
            return [];
        }

        foreach ($scopes as $scope) {
            if (! in_array($scope, ApiAuthService::SUPPORTED_SCOPES, true)) {
                return [];
            }
        }

        return $scopes;
    }

    /**
     * Mengurai batas request per menit.
     *
     * @param string|null $text nilai argumen opsional
     *
     * @return int|null batas positif, atau null bila tidak sah
     */
    private function parseRateLimit(?string $text): ?int
    {
        if ($text === null || trim($text) === '') {
            return 60;
        }

        if (ctype_digit(trim($text)) !== true) {
            return null;
        }

        $rateLimit = (int) trim($text);

        return $rateLimit >= 1 && $rateLimit <= 65535 ? $rateLimit : null;
    }
}
