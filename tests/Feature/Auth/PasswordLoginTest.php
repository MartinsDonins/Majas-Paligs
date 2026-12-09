<?php

declare(strict_types=1);

use App\Auth\MagicLinkService;
use App\Auth\PasswordAuthService;
use App\Auth\PasswordHasher;
use App\Auth\RememberCookieGuard;
use App\Auth\StepUpService;
use App\Auth\TrustedDevices;
use App\Enums\BuildingRoleType;
use App\Enums\PlatformRole;
use App\Gdpr\AccountEraser;
use App\Gdpr\GdprExporter;
use App\Livewire\Auth\Login;
use App\Livewire\Me\Security;
use App\Logging\RedactSecrets;
use App\Models\AuditEntry;
use App\Models\User;
use App\Notifications\LimiterAlert;
use App\Notifications\MagicLoginLink;
use App\Notifications\SecurityChangedNotice;
use App\Notifications\StepUpCode;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
 * AUTH-007 / ADR 0009: e-mail + password is the primary way in. Same limiter shape and identical answers as the PIN
 * login; every password change ends the other sessions; remember-me works with and without a password; a password login
 * on a trusted device asks an administrator for nothing else. Synthetic data only.
 */
beforeEach(fn () => Notification::fake());

const GOOD_PASSWORD = 'zils kaķis skrien pa jumtu';

function passwordUser(string $email, array $attributes = [], string $password = GOOD_PASSWORD): User
{
    $user = makeUser($email);
    // After makeUser(): its own email_verified_at would win over an explicit null in $attributes.
    $user->forceFill($attributes + ['password_hash' => app(PasswordHasher::class)->hash($password), 'password_set_at' => now()])->save();

    return $user->refresh();
}

function postPassword(string $email, string $password, string $remember = '1'): TestResponse
{
    return test()->post('/login/password', ['email' => $email, 'password' => $password, 'remember' => $remember]);
}

// ---- the page ----

it('shows e-mail + password first and the other ways in as secondary (LV and RU)', function (string $locale): void {
    app()->setLocale($locale);
    $response = $this->withCookie('mp_locale', $locale)->get('/login')->assertOk();

    $response->assertSee('action="'.route('login.password').'"', false)
        ->assertSee('autocomplete="current-password"', false)
        ->assertSee('autocomplete="username webauthn"', false)
        ->assertSee(trans('auth.password.forgot', [], $locale))
        ->assertSee(trans('auth.other_ways', [], $locale))
        ->assertSee('href="'.route('login.email').'"', false)
        ->assertSee('href="'.route('login.pin').'"', false)
        ->assertSee('href="'.route('join').'"', false)
        ->assertSee('data-testid="password-toggle"', false)
        ->assertSee('name="remember" value="0"', false);

    // The password form comes before the other ways in.
    $html = $response->getContent();
    expect(strpos((string) $html, 'data-testid="password-form"'))->toBeLessThan(strpos((string) $html, 'data-testid="other-ways"'));
})->with(['lv', 'ru']);

it('keeps the e-mail code login on its own page', function (): void {
    $this->get('/login/email')->assertOk()->assertSee(__('auth.email.send'))->assertSee('href="'.route('login').'"', false);
});

it('discards any query string on the login pages', function (string $path): void {
    $this->get($path.'?t=SECRET')->assertStatus(303)->assertRedirect($path);
})->with(['/login', '/login/email', '/login/forgot', '/login/reset']);

// ---- logging in ----

it('signs in with the right password, remembers the device when asked and records the login', function (): void {
    $user = passwordUser('pw-ok@example.test');

    $response = postPassword('PW-OK@example.test ', GOOD_PASSWORD)->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(collect($response->headers->getCookies())->map->getName()->all())->toContain(RememberCookieGuard::COOKIE)
        ->and($user->refresh()->last_login_at)->not->toBeNull()
        ->and(session(StepUpService::LOGIN_KEY)['method'])->toBe('password');
});

it('sets no remember cookie when the box is unchecked', function (): void {
    passwordUser('pw-noremember@example.test');

    $response = postPassword('pw-noremember@example.test', GOOD_PASSWORD, '0')->assertRedirect();

    $this->assertAuthenticated();
    expect(collect($response->headers->getCookies())->map->getName()->all())->not->toContain(RememberCookieGuard::COOKIE);
});

it('answers every failure kind identically', function (): void {
    passwordUser('pw-known@example.test');
    makeUser('pw-nopassword@example.test');
    passwordUser('pw-unverified@example.test', ['email_verified_at' => null]);
    passwordUser('pw-erased@example.test', ['anonymised_at' => now()]);

    $answers = collect([
        ['pw-known@example.test', 'wrong password here'],
        ['pw-unknown@example.test', GOOD_PASSWORD],
        ['pw-nopassword@example.test', GOOD_PASSWORD],
        ['pw-unverified@example.test', GOOD_PASSWORD],
        ['pw-erased@example.test', GOOD_PASSWORD],
        ['pw-known@example.test', ''],
    ])->map(function (array $try): array {
        $response = postPassword($try[0], $try[1]);
        $this->assertGuest();
        $response->assertSessionHasErrors(['password' => __('auth.password.failed')]);

        return [$response->getStatusCode(), $response->headers->get('Location')];
    });

    expect($answers->unique()->count())->toBe(1)
        ->and($answers->first())->toBe([302, route('login')]);
});

it('keeps the typed e-mail but never the password after a failure', function (): void {
    passwordUser('pw-keep@example.test');
    postPassword('pw-keep@example.test', 'not the password at all');

    $this->get('/login')->assertSee('value="pw-keep@example.test"', false)->assertDontSee('not the password at all');
});

it('cools an account down after 5 wrong passwords without telling anyone, while the e-mail code still works', function (): void {
    $user = passwordUser('pw-cool@example.test');

    foreach (range(1, 5) as $i) {
        postPassword('pw-cool@example.test', "wrong password {$i}");
    }

    // Even the right password now gets the generic answer.
    postPassword('pw-cool@example.test', GOOD_PASSWORD)->assertSessionHasErrors(['password' => __('auth.password.failed')]);
    $this->assertGuest();

    // The e-mail code is a different way in and is not locked.
    app(MagicLinkService::class)->request('pw-cool@example.test', '203.0.113.9');
    $code = null;
    Notification::assertSentTo($user, MagicLoginLink::class, function (MagicLoginLink $n) use (&$code): bool {
        $code = $n->code();

        return true;
    });
    $this->post('/login/code', ['email' => 'pw-cool@example.test', 'code' => $code])->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('stops password logins of an account for the day after 10 wrong ones, audits it and alerts the platform (count only)', function (): void {
    $admin = makeUser('pw-ops@example.test', ['platform_role' => PlatformRole::PlatformAdmin->value]);
    $user = passwordUser('pw-day@example.test');
    $service = app(PasswordAuthService::class);

    foreach (range(1, 10) as $i) {
        // A fresh IP each time and the 15-min cooldown waited out: only the daily counter is left.
        $this->travel(16)->minutes();
        expect($service->attempt('pw-day@example.test', "wrong password {$i}", "198.51.{$i}.7")->ok())->toBeFalse();
    }

    $this->travel(16)->minutes();
    expect($service->attempt('pw-day@example.test', GOOD_PASSWORD, '198.51.100.99')->status)->toBe('failed')
        ->and(AuditEntry::query()->platformChain()->where('action', 'password.locked')->count())->toBe(1);

    Notification::assertSentTo($admin, LimiterAlert::class, fn (LimiterAlert $a): bool => $a->limiter === 'password-account-lock' && $a->buildingName === null);

    $this->travel(25)->hours();
    expect($service->attempt('pw-day@example.test', GOOD_PASSWORD, '198.51.100.99')->ok())->toBeTrue();
});

it('shows the calm device cooldown after 20 wrong passwords from one IP', function (): void {
    foreach (range(1, 20) as $i) {
        postPassword("pw-spray{$i}@example.test", 'some wrong password');
    }

    postPassword('pw-spray-last@example.test', 'some wrong password')
        ->assertSessionHasErrors(['password' => __('auth.password.cooldown', ['minutes' => 60])]);
});

it('only alerts on the platform-wide failure rate, it never blocks a login', function (): void {
    config(['majas.password.global_failed_alert_per_hour' => 3, 'majas.password.global_unknown_alert_per_hour' => 2]);
    $admin = makeUser('pw-global-ops@example.test', ['platform_role' => PlatformRole::PlatformAdmin->value]);
    $user = passwordUser('pw-global@example.test');
    $service = app(PasswordAuthService::class);

    foreach (range(1, 4) as $i) {
        $service->attempt("pw-nobody{$i}@example.test", 'wrong password!', "192.0.2.{$i}");
    }

    Notification::assertSentTo($admin, LimiterAlert::class, fn (LimiterAlert $a): bool => $a->limiter === 'password-global');
    Notification::assertSentTo($admin, LimiterAlert::class, fn (LimiterAlert $a): bool => $a->limiter === 'password-global-unknown');
    expect($service->attempt('pw-global@example.test', GOOD_PASSWORD, '192.0.2.50')->user?->is($user))->toBeTrue();
});

it('rehashes an old-cost hash on the next successful login', function (): void {
    $user = makeUser('pw-rehash@example.test');
    $user->forceFill(['password_hash' => password_hash(GOOD_PASSWORD, PASSWORD_ARGON2ID, ['memory_cost' => 2048, 'time_cost' => 2, 'threads' => 1])])->save();

    expect(app(PasswordAuthService::class)->attempt('pw-rehash@example.test', GOOD_PASSWORD, '192.0.2.1')->ok())->toBeTrue();
    expect(password_get_info((string) $user->refresh()->password_hash)['options']['memory_cost'])->toBe((int) config('majas.password.argon.memory'));
});

it('counts a password login as the any-level step-up, never as a second factor', function (): void {
    $b = makeBuilding('pw-elder', 1, 1, open: true);
    $elder = passwordUser('pw-elder@example.test');
    member($elder, $b, 1);
    grantRole($elder, $b, BuildingRoleType::SectionElder, 1);

    postPassword('pw-elder@example.test', GOOD_PASSWORD)->assertRedirect();

    $stepUp = app(StepUpService::class);
    expect($stepUp->hasFresh($elder))->toBeTrue()
        ->and($stepUp->hasFreshMfa($elder))->toBeFalse()
        ->and($stepUp->hasFreshStrongMfa($elder))->toBeFalse();
});

it('never verifies the e-mail or marks an e-mail step-up on a password login', function (): void {
    $user = passwordUser('pw-noverify@example.test');
    $verifiedAt = $user->email_verified_at;

    postPassword('pw-noverify@example.test', GOOD_PASSWORD);

    expect($user->refresh()->email_verified_at?->getTimestamp())->toBe($verifiedAt?->getTimestamp())
        ->and(session(StepUpService::SESSION_KEY)['method'])->toBe('password');
});

// ---- administrators: password + trusted device = nothing else ----

it('asks an administrator on a trusted device for nothing after the password, and opens the platform panel', function (): void {
    $secret = app(Google2FA::class)->generateSecretKey(32);
    $admin = passwordUser('pw-admin-trusted@example.test', ['platform_role' => PlatformRole::PlatformAdmin->value, 'app_authentication_secret' => $secret]);

    // Earlier visit: TOTP step-up + "Uzticēties šai ierīcei 30 dienas".
    $this->actingAs($admin);
    steppedUp($admin, 'totp');
    $this->get('/me/security');
    app(TrustedDevices::class)->trust($admin, request(), 'totp');
    $trust = (string) Cookie::queued(TrustedDevices::COOKIE)?->getValue();
    expect($trust)->not->toBe('');

    // Later: signed out, fresh session, the device keeps its trusted cookie.
    Auth::guard('web')->logout();
    session()->flush();
    Auth::forgetGuards();

    $this->withCookie(TrustedDevices::COOKIE, $trust);
    $login = postPassword('pw-admin-trusted@example.test', GOOD_PASSWORD);
    $login->assertRedirect(route('home.redirect', absolute: false));
    expect($login->headers->get('Location'))->not->toContain('/me/passkey');

    $this->withCookie(TrustedDevices::COOKIE, $trust)->get('/admin/platform')->assertOk();
});

it('still offers a passkey to an administrator on an untrusted device and keeps the panel behind the second factor', function (): void {
    $admin = passwordUser('pw-admin-new@example.test', ['platform_role' => PlatformRole::PlatformAdmin->value]);

    postPassword('pw-admin-new@example.test', GOOD_PASSWORD)->assertRedirect(route('me.passkey'));
    $this->assertAuthenticatedAs($admin);
    $this->get('/admin/platform')->assertRedirect(route('step-up'));

    // A (possibly phished) password alone never enrols the first passkey / authenticator of an MFA role: the mailbox
    // is proven once first (e-mail step-up code), then the passkey can be added.
    $stepUp = app(StepUpService::class);
    expect($stepUp->hasFresh($admin))->toBeFalse()
        ->and($stepUp->mayAddFactor($admin))->toBeFalse()
        ->and($stepUp->mayChangePassword($admin))->toBeFalse();

    $stepUp->sendEmailCode($admin);
    $code = null;
    Notification::assertSentTo($admin, StepUpCode::class, function ($n) use (&$code): bool {
        $code = (fn () => $this->code)->call($n);

        return true;
    });
    expect($stepUp->verifyEmailCode($admin, (string) $code))->toBeTrue()
        ->and($stepUp->mayAddFactor($admin))->toBeTrue();
});

it('lets a resident (no MFA role) add a first passkey right after a password login', function (): void {
    $user = passwordUser('pw-resident-factor@example.test');

    postPassword('pw-resident-factor@example.test', GOOD_PASSWORD)->assertRedirect();

    expect(app(StepUpService::class)->mayAddFactor($user))->toBeTrue();
});

it('sends an expired password form back to /login with the e-mail kept instead of the 419 page', function (): void {
    passwordUser('pw-expired@example.test');
    // CSRF is skipped in unit tests; switch that off for this request only.
    $this->app->instance('env', 'local');

    $this->withSession(['_token' => 'live-token'])
        ->post('/login/password', ['_token' => 'dead-token', 'email' => 'pw-expired@example.test', 'password' => GOOD_PASSWORD])
        ->assertRedirect(route('login'));
    $this->assertGuest();

    $this->app->instance('env', 'testing');
    $this->get('/login')->assertSee(__('auth.password.form_expired'))->assertSee('value="pw-expired@example.test"', false)
        ->assertDontSee(GOOD_PASSWORD);
});

// ---- remember me with and without a password ----

/** The cookie SessionGuard::queueRecallerCookie() writes for $user. */
function pwRecaller(User $user): string
{
    if ($user->remember_token === null) {
        $user->forceFill(['remember_token' => Str::random(60)])->save();
    }

    /** @var RememberCookieGuard $guard */
    $guard = Auth::guard('web');

    return $user->id.'|'.$user->remember_token.'|'.$guard->hashPasswordForCookie($user->getAuthPassword());
}

it('logs a remembered user back in from the cookie alone, with and without a password', function (bool $withPassword): void {
    $user = $withPassword ? passwordUser('pw-remember-yes@example.test') : makeUser('pw-remember-no@example.test');
    $cookie = pwRecaller($user->refresh());
    Auth::forgetGuards();

    $this->withCookie(RememberCookieGuard::COOKIE, $cookie)->get('/me/security')->assertOk();

    $this->assertAuthenticatedAs($user);
    expect(Auth::guard('web')->viaRemember())->toBeTrue();
})->with(['with a password' => true, 'without a password' => false]);

it('keeps the remember cookie of the device that changed the password and refuses it everywhere else', function (): void {
    $user = passwordUser('pw-remember-change@example.test');
    $oldCookie = pwRecaller($user->refresh());
    Auth::forgetGuards();

    // This device: remembered, then a fresh step-up (a password login of this session).
    $this->withCookie(RememberCookieGuard::COOKIE, $oldCookie)->get('/me/security')->assertOk();
    steppedUp($user, 'password');

    Livewire::withCookie(RememberCookieGuard::COOKIE, $oldCookie)->test(Security::class)
        ->set('password', 'jauna parole ar vairākiem vārdiem')
        ->set('password_confirmation', 'jauna parole ar vairākiem vārdiem')
        ->call('savePassword')
        ->assertHasNoErrors();

    $newCookie = Cookie::queued(RememberCookieGuard::COOKIE)?->getValue();
    expect($newCookie)->not->toBeNull()->and($newCookie)->not->toBe($oldCookie);

    // Another device with the old cookie (and no session) is out. (No logout() here: it would rotate the token.)
    session()->flush();
    Auth::forgetGuards();
    $this->withCookie(RememberCookieGuard::COOKIE, $oldCookie)->get('/me/security')->assertRedirect(route('login'));
    $this->assertGuest();

    // This device comes back from its re-issued cookie.
    Auth::forgetGuards();
    $this->withCookie(RememberCookieGuard::COOKIE, (string) $newCookie)->get('/me/security')->assertOk();
    $this->assertAuthenticatedAs($user);
});

// ---- setting a password in "Ieeja un drošība" ----

it('needs a fresh step-up before a password can be set', function (): void {
    $user = makeUser('pw-set-stepup@example.test');
    $this->actingAs($user);

    Livewire::test(Security::class)
        ->set('password', 'jauna parole ar vairākiem vārdiem')
        ->set('password_confirmation', 'jauna parole ar vairākiem vārdiem')
        ->call('savePassword')
        ->assertRedirect(route('step-up', absolute: false));

    expect($user->refresh()->password_hash)->toBeNull()
        ->and(session(StepUpService::LEVEL_KEY))->toBe('any');
});

it('needs a passkey / TOTP of this session when the account has a second factor (a trusted device is not enough)', function (): void {
    $secret = app(Google2FA::class)->generateSecretKey(32);
    $user = makeUser('pw-set-strong@example.test', ['app_authentication_secret' => $secret]);
    $this->actingAs($user);
    steppedUp($user, 'trusted');

    Livewire::test(Security::class)
        ->set('password', 'jauna parole ar vairākiem vārdiem')
        ->set('password_confirmation', 'jauna parole ar vairākiem vārdiem')
        ->call('savePassword')
        ->assertRedirect(route('step-up', absolute: false));
    expect(session(StepUpService::LEVEL_KEY))->toBe('strong')->and($user->refresh()->password_hash)->toBeNull();

    steppedUp($user, 'totp');
    Livewire::test(Security::class)
        ->set('password', 'jauna parole ar vairākiem vārdiem')
        ->set('password_confirmation', 'jauna parole ar vairākiem vārdiem')
        ->call('savePassword')
        ->assertHasNoErrors();
    expect($user->refresh()->password_hash)->not->toBeNull();
});

it('sets the password: Argon2id, epoch bump, other sessions out, this one stays, audited and mailed', function (): void {
    $user = makeUser('pw-set@example.test');
    $epoch = (int) $user->auth_epoch;
    $this->actingAs($user);
    steppedUp($user, 'email');

    Livewire::test(Security::class)
        ->assertSee(__('me.security.password_set'))
        ->set('password', 'jauna parole ar vairākiem vārdiem')
        ->set('password_confirmation', 'jauna parole ar vairākiem vārdiem')
        ->call('savePassword')
        ->assertHasNoErrors()
        ->assertSet('password', '')
        ->assertRedirect(route('me.security'));

    $user->refresh();
    expect(password_get_info((string) $user->password_hash)['algoName'])->toBe('argon2id')
        ->and($user->password_set_at)->not->toBeNull()
        ->and($user->auth_epoch)->toBe($epoch + 1)
        ->and(AuditEntry::query()->platformChain()->where('action', 'account.password_set')->count())->toBe(1);
    Notification::assertSentTo($user, SecurityChangedNotice::class, fn (SecurityChangedNotice $n): bool => $n->kind === 'password_set');

    // This session was re-synced; a session with the old epoch is ended.
    $this->get('/me/security')->assertOk();
    $this->withSession(['mp.epoch' => $epoch])->get('/me/security')->assertRedirect(route('login'));

    // The new password works.
    Auth::guard('web')->logout();
    expect(app(PasswordAuthService::class)->attempt('pw-set@example.test', 'jauna parole ar vairākiem vārdiem', '192.0.2.8')->ok())->toBeTrue();
});

it('keeps an administrator signed in to the panel after changing the password in the same session', function (): void {
    $secret = app(Google2FA::class)->generateSecretKey(32);
    $admin = passwordUser('pw-admin-change@example.test', ['platform_role' => PlatformRole::PlatformAdmin->value, 'app_authentication_secret' => $secret]);
    $this->actingAs($admin);
    steppedUp($admin, 'totp');
    $this->get('/admin/platform')->assertOk();

    Livewire::test(Security::class)
        ->set('password', 'cita parole ar vairākiem vārdiem')
        ->set('password_confirmation', 'cita parole ar vairākiem vārdiem')
        ->call('savePassword')
        ->assertHasNoErrors();

    $this->get('/admin/platform')->assertOk();
    $this->assertAuthenticatedAs($admin);
    expect(AuditEntry::query()->platformChain()->where('action', 'account.password_changed')->count())->toBe(1);
});

it('refuses weak, short and mismatched passwords and keeps none of them in the component', function (string $password, string $confirmation, string $message): void {
    $user = makeUser('pw-weak@example.test');
    $this->actingAs($user);
    steppedUp($user, 'email');

    Livewire::test(Security::class)
        ->set('password', $password)
        ->set('password_confirmation', $confirmation)
        ->call('savePassword')
        ->assertHasErrors(['password' => __($message, ['min' => 10])])
        ->assertSet('password', '')
        ->assertSet('password_confirmation', '');

    expect($user->refresh()->password_hash)->toBeNull();
})->with([
    'short' => ['īsa', 'īsa', 'auth.password.too_short'],
    'common' => ['Parole2024!', 'Parole2024!', 'auth.password.weak'],
    'mismatch' => ['zils kaķis skrien pa jumtu', 'zils kaķis skrien pa jumt', 'auth.password.mismatch'],
]);

it('removes the password behind the same step-up', function (): void {
    $user = passwordUser('pw-remove@example.test');
    $this->actingAs($user);
    steppedUp($user, 'email');

    Livewire::test(Security::class)->call('removePassword')->assertRedirect(route('me.security'));

    expect($user->refresh()->password_hash)->toBeNull()
        ->and(AuditEntry::query()->platformChain()->where('action', 'account.password_removed')->count())->toBe(1);
});

it('explains that a password needs an e-mail to accounts that sign in with the PIN', function (): void {
    $user = User::query()->create(['login_handle' => '1-K7MQ', 'locale' => 'lv']);
    $this->actingAs($user);

    Livewire::test(Security::class)->assertSee(__('me.security.password_needs_email'))->assertDontSee(__('me.security.password_set'));
});

// ---- data protection ----

it('exports whether a password is set (never the hash) and erases it with the account', function (): void {
    $user = passwordUser('pw-gdpr@example.test');
    $hash = (string) $user->password_hash;

    expect($user->toArray())->not->toHaveKey('password_hash');

    $export = (new GdprExporter('pw-test'))->collect($user);
    expect($export['account']['has_password'])->toBeTrue()
        ->and($export['account']['password_set_at'])->not->toBeNull()
        ->and((string) json_encode($export))->not->toContain($hash);

    app(AccountEraser::class)->erase($user->refresh());
    $tomb = User::withTrashed()->findOrFail($user->id);
    expect($tomb->password_hash)->toBeNull()->and($tomb->password_set_at)->toBeNull();
});

it('redacts passwords and reset paths from logs', function (): void {
    $scrubbed = RedactSecrets::scrub(['password' => 'x', 'password_confirmation' => 'y', 'nested' => ['current_password' => 'z']]);

    expect($scrubbed)->toBe(['password' => '[redacted]', 'password_confirmation' => '[redacted]', 'nested' => ['current_password' => '[redacted]']])
        ->and(RedactSecrets::scrubString('GET /login/reset/abcDEF123 and https://x.test/login/reset#t=SECRET'))
        ->toBe('GET /login/reset/[redacted] and https://x.test/login/reset');
});

it('renders the Login component for Livewire as well', function (): void {
    Livewire::test(Login::class)->assertSee(__('auth.password.label'))->assertSee(__('auth.pin_way'));
});
