<?php

declare(strict_types=1);

use App\Casts\Bytea;

/*
 * bytea ↔ binary (0.0.38 fix): pdo_pgsql streams the RAW bytes, so a stream is never re-read as the "\x…" text form —
 * otherwise the 1 in 65,536 random values (HMAC blind indexes, nonces) that begin with the bytes "\x" were mangled
 * (hex2bin() on binary → ErrorException / wrong value). Strings stay the hex text form.
 */
function byteaStream(string $bytes): mixed
{
    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

it('returns streamed raw bytes unchanged, also when they start with the bytes "\\x"', function (): void {
    $raw = '\\x'.random_bytes(30);

    expect(Bytea::decode(byteaStream($raw)))->toBe($raw);

    $stream = byteaStream($raw);
    expect(Bytea::decode($stream))->toBe($raw)->and(Bytea::decode($stream))->toBe($raw); // re-read from offset 0
});

it('reads the hex text form of strings and round-trips the literal', function (): void {
    $binary = random_bytes(32);

    expect(Bytea::decode(Bytea::literal($binary)))->toBe($binary)
        ->and(Bytea::decode('\\x4142'))->toBe('AB')
        ->and(Bytea::decode(null))->toBeNull();
});
