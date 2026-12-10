<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Support\Facades\Cache;

/**
 * Argon2id hashing for PINs and temporary reset codes (PLANNING §4.5). The dummy verify keeps the timing of an
 * unknown handle identical to a wrong PIN.
 */
class PinHasher
{
    private ?string $dummyHash = null;

    public function hash(#[\SensitiveParameter] string $secret): string
    {
        return password_hash($secret, PASSWORD_ARGON2ID, $this->options());
    }

    public function verify(#[\SensitiveParameter] string $secret, string $hash): bool
    {
        return password_verify($secret, $hash);
    }

    /**
     * Burn the same CPU/memory as a real verification (unknown handle, locked handle) — and ONLY that: the dummy hash
     * is made once per cost setting and kept in the cache (AUTH-008, same as PasswordHasher). A fresh hash per request
     * made an unknown handle cost one hash + one verify against a wrong PIN's single verify — a timing oracle for
     * which handles exist. The hash of a random throw-away string is not a secret.
     */
    public function dummyVerify(#[\SensitiveParameter] string $secret): void
    {
        $options = $this->options();
        $this->dummyHash ??= (string) Cache::rememberForever(
            'pin-dummy-hash:'.$options['memory_cost'].':'.$options['time_cost'].':'.$options['threads'],
            fn (): string => password_hash('dummy-'.bin2hex(random_bytes(16)), PASSWORD_ARGON2ID, $options),
        );
        password_verify($secret, $this->dummyHash);
    }

    /**
     * @return array{memory_cost: int, time_cost: int, threads: int}
     */
    private function options(): array
    {
        return [
            'memory_cost' => (int) config('majas.pin.argon.memory_cost', 65536),
            'time_cost' => (int) config('majas.pin.argon.time_cost', 4),
            'threads' => 1,
        ];
    }
}
