<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Auth\LoginOutcome;
use App\Domain\Auth\LoginResult;
use App\Models\UserModel;
use CodeIgniter\Session\SessionInterface;
use DateTimeImmutable;

/**
 * Mengelola autentikasi pengguna dan sesi login aplikasi.
 *
 * Lapisan Service memegang urutan pemeriksaan (pembatasan percobaan, verifikasi
 * password, pencatatan waktu login, dan pengelolaan sesi) agar Controller tetap
 * tipis. Data pengguna disimpan di sesi sebagai array agar filter dapat memeriksa
 * role tanpa query tambahan pada setiap request.
 *
 * Aturan bisnis: docs/TASKS.md T-003 dan docs/PRD.md §2.3.
 */
final class AuthService
{
    /**
     * Kunci sesi yang menyimpan data pengguna yang sedang login.
     */
    public const SESSION_KEY = 'auth_user';

    /**
     * @param UserModel             $users   akses data akun pengguna
     * @param LoginAttemptLimiter   $limiter pembatas percobaan login gagal
     * @param SessionInterface      $session sesi aplikasi
     */
    public function __construct(
        private readonly UserModel $users,
        private readonly LoginAttemptLimiter $limiter,
        private readonly SessionInterface $session,
    ) {
    }

    /**
     * Memeriksa kredensial dan membuat sesi login bila berhasil.
     *
     * Aturan bisnis: maksimum 5 kegagalan dalam 15 menit per kombinasi
     * username dan alamat IP (docs/TASKS.md T-003).
     *
     * @param string               $username  username yang dikirim form
     * @param string               $password  password mentah dari form
     * @param string               $ipAddress alamat IP peminta, dipakai sebagai bagian kunci pembatas
     * @param DateTimeImmutable    $now       waktu percobaan login
     *
     * @return LoginResult hasil autentikasi beserta data pengguna bila berhasil
     *
     * Contoh: username "admin" dan password benar => LoginOutcome::Success.
     */
    public function attempt(
        string $username,
        #[\SensitiveParameter] string $password,
        string $ipAddress,
        DateTimeImmutable $now,
    ): LoginResult {
        $identity = $this->identityKey($username, $ipAddress);

        if ($this->limiter->isLimited($identity)) {
            return LoginResult::failure(LoginOutcome::Throttled);
        }

        $user = $this->users->findActiveByUsername(trim($username));

        if ($user === null || ! password_verify($password, (string) $user['password_hash'])) {
            $this->limiter->recordFailure($identity);

            return LoginResult::failure(LoginOutcome::InvalidCredentials);
        }

        $this->limiter->clear($identity);
        $this->users->update((int) $user['id'], [
            'last_login_at' => $now->format('Y-m-d H:i:s'),
        ]);
        $this->storeSession($user);

        return LoginResult::success($user);
    }

    /**
     * Menghapus sesi login pengguna saat ini.
     */
    public function logout(): void
    {
        $this->session->remove(self::SESSION_KEY);
        $this->session->destroy();
    }

    /**
     * Mengambil data pengguna yang sedang login dari sesi.
     *
     * @return array<string, mixed>|null data sesi pengguna, atau null bila belum login
     */
    public function currentUser(): ?array
    {
        $user = $this->session->get(self::SESSION_KEY);

        return is_array($user) ? $user : null;
    }

    /**
     * Menandakan apakah ada pengguna yang sedang login.
     *
     * @return bool true bila sesi login tersedia
     */
    public function isAuthenticated(): bool
    {
        return $this->currentUser() !== null;
    }

    /**
     * Menandakan apakah pengguna wajib mengganti password sebelum memakai aplikasi.
     *
     * @return bool true bila password harus diganti lebih dahulu
     */
    public function mustChangePassword(): bool
    {
        $user = $this->currentUser();

        return $user !== null && (bool) ($user['must_change_password'] ?? false);
    }

    /**
     * Mengganti password pengguna setelah memverifikasi password lama.
     *
     * Aturan bisnis: pengguna yang berhasil mengganti password tidak lagi
     * ditandai wajib ganti password.
     *
     * @param int    $userId          primary key pengguna yang sedang login
     * @param string $currentPassword password lama dari form
     * @param string $newPassword     password baru yang sudah lolos validasi
     *
     * @return bool true bila password lama cocok dan password berhasil diperbarui
     *
     * Contoh: password lama benar => hash baru tersimpan dan sesi diperbarui.
     */
    public function changePassword(
        int $userId,
        #[\SensitiveParameter] string $currentPassword,
        #[\SensitiveParameter] string $newPassword,
    ): bool {
        $user = $this->users->findById($userId);

        if ($user === null || ! password_verify($currentPassword, (string) $user['password_hash'])) {
            return false;
        }

        $this->users->updatePassword($userId, password_hash($newPassword, PASSWORD_DEFAULT));
        $this->clearMustChangePassword($userId);

        return true;
    }

    /**
     * Menyusun kunci pembatas percobaan dari username dan alamat IP.
     *
     * @param string $username  username yang dikirim form
     * @param string $ipAddress alamat IP peminta
     *
     * @return string kunci stabil untuk LoginAttemptLimiter
     */
    private function identityKey(string $username, string $ipAddress): string
    {
        return mb_strtolower(trim($username)) . '|' . $ipAddress;
    }

    /**
     * Menyimpan data pengguna ke sesi dan memperbarui ID sesi.
     *
     * ID sesi dibuat ulang setelah login berhasil untuk mencegah session
     * fixation.
     *
     * @param array<string, mixed> $user baris pengguna yang berhasil login
     */
    private function storeSession(array $user): void
    {
        $this->session->regenerate(true);
        $this->session->set(self::SESSION_KEY, [
            'id'                   => (int) $user['id'],
            'username'             => (string) $user['username'],
            'name'                 => (string) $user['name'],
            'role'                 => (string) $user['role'],
            'department_id'        => $user['department_id'] !== null ? (int) $user['department_id'] : null,
            'must_change_password' => (bool) ($user['must_change_password'] ?? false),
        ]);
    }

    /**
     * Menghapus penanda wajib ganti password dari sesi pengguna aktif.
     *
     * @param int $userId primary key pengguna yang passwordnya baru diubah
     */
    private function clearMustChangePassword(int $userId): void
    {
        $current = $this->currentUser();

        if ($current === null || (int) $current['id'] !== $userId) {
            return;
        }

        $current['must_change_password'] = false;
        $this->session->set(self::SESSION_KEY, $current);
    }
}
