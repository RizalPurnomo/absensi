<?php

declare(strict_types=1);

namespace App\Domain\Auth;

/**
 * Pasangan hasil autentikasi dan data pengguna yang berhasil login.
 *
 * Objek ini murni PHP (tanpa CI4/DB) agar mudah dites dan tidak membawa
 * ketergantungan framework ke lapisan Domain.
 */
final readonly class LoginResult
{
    /**
     * @param LoginOutcome          $outcome status hasil autentikasi
     * @param array<string, mixed>|null $user baris pengguna bila berhasil
     */
    private function __construct(
        public LoginOutcome $outcome,
        public ?array $user,
    ) {
    }

    /**
     * Membuat hasil login yang berhasil.
     *
     * @param array<string, mixed> $user baris pengguna yang terautentikasi
     *
     * @return self hasil login berhasil
     */
    public static function success(array $user): self
    {
        return new self(LoginOutcome::Success, $user);
    }

    /**
     * Membuat hasil login yang gagal.
     *
     * @param LoginOutcome $outcome alasan kegagalan
     *
     * @return self hasil login gagal tanpa data pengguna
     */
    public static function failure(LoginOutcome $outcome): self
    {
        return new self($outcome, null);
    }

    /**
     * Menandakan apakah autentikasi berhasil.
     *
     * @return bool true bila berhasil
     */
    public function isSuccess(): bool
    {
        return $this->outcome === LoginOutcome::Success;
    }
}
