<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * Argon2id for account passwords through Laravel's hashing (ADR 0009). The cost comes from `majas.password.argon`
 * (the same MAJAS_ARGON_* knobs as the PIN hasher: PHP defaults in production, cheap only in tests). The dummy
 * verify keeps an unknown e-mail, an account without a password and a locked account as slow as a wrong password.
 */
class PasswordHasher
{
    private ?string $dummyHash = null;

    public function hash(#[\SensitiveParameter] string $password): string
    {
        return $this->driver()->make($password, $this->options());
    }

    public function verify(#[\SensitiveParameter] string $password, string $hash): bool
    {
        // A hash written with other parameters (or another algorithm) still verifies; needsRehash() upgrades it.
        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return $this->driver()->needsRehash($hash, $this->options());
    }

    /**
     * Burn the same CPU / memory as a real verification — and ONLY that: the dummy hash is made once per cost setting
     * and kept in the cache, so the dummy path is one verify like a wrong password (a fresh hash per request would make
     * unknown e-mails twice as slow — a timing oracle).
     */
    public function dummyVerify(#[\SensitiveParameter] string $password): void
    {
        $options = $this->options();
        $this->dummyHash ??= (string) Cache::rememberForever(
            'pw-dummy-hash:'.$options['memory'].':'.$options['time'].':'.$options['threads'],
            fn (): string => $this->hash('dummy-'.bin2hex(random_bytes(16))),
        );
        password_verify($password, $this->dummyHash);
    }

    private function driver(): Hasher
    {
        return Hash::driver('argon2id');
    }

    /**
     * @return array{memory: int, time: int, threads: int}
     */
    private function options(): array
    {
        return [
            'memory' => (int) config('majas.password.argon.memory', 65536),
            'time' => (int) config('majas.password.argon.time', 4),
            'threads' => (int) config('majas.password.argon.threads', 1),
        ];
    }
}
