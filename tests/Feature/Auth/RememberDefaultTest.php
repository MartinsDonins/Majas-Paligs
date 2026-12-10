<?php

declare(strict_types=1);

use App\Auth\PendingCodeStep;
use App\Auth\PinHasher;
use App\Auth\RememberDefault;
use App\Livewire\Auth\EmailLogin;
use App\Livewire\Auth\PinLogin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 * R5 (UI-013 e): "Atcerēties šo telefonu" is ticked by default on a phone / tablet only. A computer — more often shared
 * (family PC, library, office) — starts unticked and the label says "Atcerēties šo datoru". The person can always change it.
 */
const DESKTOP_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
const PHONE_UA = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36';
const IPHONE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

function rememberRequest(string $ua, ?string $mobileHint = null): Request
{
    $request = Request::create('/login', 'GET', server: ['HTTP_USER_AGENT' => $ua]);
    if ($mobileHint !== null) {
        $request->headers->set('Sec-CH-UA-Mobile', $mobileHint);
    }

    return $request;
}

it('ticks remember-me on phones and tablets only', function (): void {
    expect(RememberDefault::for(rememberRequest(PHONE_UA)))->toBeTrue()
        ->and(RememberDefault::for(rememberRequest(IPHONE_UA)))->toBeTrue()
        ->and(RememberDefault::for(rememberRequest(DESKTOP_UA)))->toBeFalse()
        ->and(RememberDefault::for(rememberRequest('')))->toBeFalse()
        // The client hint wins over the User-Agent ("Request desktop site" on a phone, a desktop with a phone UA).
        ->and(RememberDefault::for(rememberRequest(DESKTOP_UA, '?1')))->toBeTrue()
        ->and(RememberDefault::for(rememberRequest(PHONE_UA, '?0')))->toBeFalse();
});

it('renders the password login form unticked on a computer and ticked on a phone', function (): void {
    $desktop = $this->withHeader('User-Agent', DESKTOP_UA)->get('/login')->assertOk();
    $desktop->assertSee(__('auth.remember_computer'))->assertDontSee(__('auth.remember'));
    expect($desktop->getContent())->not->toMatch('/name="remember" value="1"[^>]*checked/');

    $phone = $this->withHeader('User-Agent', PHONE_UA)->get('/login')->assertOk();
    $phone->assertSee(__('auth.remember'));
    expect($phone->getContent())->toMatch('/name="remember" value="1"[^>]*checked/');
});

it('starts the Livewire ways in with the same device default', function (string $ua, bool $expected): void {
    Livewire::withHeaders(['User-Agent' => $ua])->test(EmailLogin::class)->assertSet('remember', $expected);
    Livewire::withHeaders(['User-Agent' => $ua])->test(PinLogin::class)->assertSet('remember', $expected);
})->with([
    'computer' => [DESKTOP_UA, false],
    'phone' => [PHONE_UA, true],
]);

it('keeps the choice the person made for a pending e-mail code over the device default', function (): void {
    PendingCodeStep::rememberLogin('keep@example.test', true);

    Livewire::withHeaders(['User-Agent' => DESKTOP_UA])->test(EmailLogin::class)->assertSet('sent', true)->assertSet('remember', true);
});

it('renders the magic-link confirm page with the device default', function (): void {
    $desktop = $this->withHeader('User-Agent', DESKTOP_UA)->get('/login/confirm')->assertOk();
    expect($desktop->getContent())->not->toMatch('/name="remember" value="1"[^>]*checked/');

    $phone = $this->withHeader('User-Agent', IPHONE_UA)->get('/login/confirm')->assertOk();
    expect($phone->getContent())->toMatch('/name="remember" value="1"[^>]*checked/');
});

it('keeps one cached dummy PIN hash per cost setting (no fresh Argon2id hash per unknown handle)', function (): void {
    Cache::flush();
    app(PinHasher::class)->dummyVerify('123456');
    $keys = array_values(array_filter(
        ['pin-dummy-hash:'.config('majas.pin.argon.memory_cost', 65536).':'.config('majas.pin.argon.time_cost', 4).':1'],
        static fn (string $k): bool => Cache::has($k),
    ));
    expect($keys)->toHaveCount(1);
    $hash = Cache::get($keys[0]);
    expect($hash)->toStartWith('$argon2id$');

    // A new hasher (next request) reuses it instead of hashing again.
    (new PinHasher)->dummyVerify('654321');
    expect(Cache::get($keys[0]))->toBe($hash);
});
