<?php

declare(strict_types=1);

use App\Auth\WeakPasswordRule;
use Illuminate\Support\Facades\Validator;

/*
 * ADR 0009: offline deny-list + patterns, like WeakPinRule. No online lookup.
 */
it('refuses guessable passwords', function (string $password, string $reason): void {
    expect((new WeakPasswordRule('janis.berzins@example.test'))->weakReason($password))->toBe($reason);
})->with([
    ['aaaaaaaaaaaa', 'few_characters'],
    ['abababab1212', 'few_characters'],
    ['1234567890', 'sequence'],
    ['0987654321', 'sequence'],
    ['qwertyuiop', 'sequence'],
    ['asdf123456', 'sequence'],
    ['qwer!123456', 'sequence'],
    ['987654zyxw', 'sequence'],
    ['abcdefghijk', 'sequence'],
    ['йцукенгшщз', 'sequence'],
    ['password123', 'common'],
    ['Parole2024!', 'common'],
    ['P@ssw0rd2024', 'common'],
    ['manaparole1', 'common'],
    ['Latvija1918!', 'common'],
    ['пароль12345', 'common'],
    ['1q2w3e4r5t6y', 'common'],
    ['!!iloveyou!!', 'common'],
    ['berzins-2026x', 'personal'],
    ['Kaimini-mana-maja', 'personal'],
]);

it('accepts passphrases and random passwords', function (string $password): void {
    expect((new WeakPasswordRule('janis.berzins@example.test'))->weakReason($password))->toBeNull();
})->with([
    'zils kaķis skrien pa jumtu',
    'vecā liepa zied maijā',
    'Tr7#kQ2m!xVb',
    'зелёный чайник на окне',
]);

it('checks the length before anything else', function (): void {
    $short = Validator::make(['p' => 'Kx7#q'], ['p' => [new WeakPasswordRule]]);
    $long = Validator::make(['p' => str_repeat('Kx7#q', 30)], ['p' => [new WeakPasswordRule]]);
    $ok = Validator::make(['p' => 'zils kaķis skrien pa jumtu'], ['p' => [new WeakPasswordRule]]);

    expect($short->errors()->first('p'))->toBe(__('auth.password.too_short', ['min' => 10]))
        ->and($long->errors()->first('p'))->toBe(__('auth.password.too_long', ['max' => 128]))
        ->and($ok->passes())->toBeTrue();
});
