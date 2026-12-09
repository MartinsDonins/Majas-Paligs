<?php

declare(strict_types=1);

use App\Auth\PasswordAuthService;
use App\Auth\PasswordHasher;
use App\Auth\RememberCookieGuard;
use App\Auth\StepUpService;
use App\Enums\LoginTokenPurpose;
use App\Enums\PlatformRole;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\ResetPassword;
use App\Models\AuditEntry;
use App\Models\LoginToken;
use App\Models\User;
use App\Notifications\PasswordResetLink;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * AUTH-007 / ADR 0009: "Aizmirsu paroli" and the "set your password" link of majas:platform-admin / majas:password-link —
 * a one-time, 60-minute fragment link (#t=…), hashed at rest, the same answer for unknown addresses, never printed.
 */
beforeEach(fn () => Notification::fake());

const NEW_PASSWORD = 'vecā liepa zied maijā';

/** Request a reset link for $email and return the token from the mail (the fragment of the link). */
function requestResetToken(string $email): string
{
    Livewire::test(ForgotPassword::class)->set('email', $email)->call('send')->assertSet('sent', true);

    $token = null;
    Notification::assertSentTo(User::query()->where('email', $email)->firstOrFail(), PasswordResetLink::class, function (PasswordResetLink $n) use (&$token): bool {
        $token = explode('#t=', $n->url())[1] ?? null;

        return true;
    });

    return (string) $token;
}

it('mails a fragment link for a known address and answers an unknown one the same way', function (): void {
    $user = makeUser('reset-known@example.test');

    Livewire::test(ForgotPassword::class)->set('email', 'reset-unknown@example.test')->call('send')
        ->assertSet('sent', true)->assertSee(__('auth.password.forgot_sent', ['minutes' => 60]));
    Notification::assertNothingSent();

    $token = requestResetToken('reset-known@example.test');

    expect($token)->toMatch('/^[A-Za-z0-9_-]{43}$/');
    Notification::assertSentTo($user, PasswordResetLink::class, function (PasswordResetLink $n) use ($user): bool {
        $mail = $n->toMail($user);

        return str_starts_with($n->url(), url('/login/reset').'#t=') && ! str_contains($n->url(), '?')
            && ! $n->setup && $mail->subject === __('mail.password.reset.subject');
    });

    // Only a hash is stored, valid for 60 minutes.
    $row = LoginToken::query()->where('purpose', LoginTokenPurpose::PasswordReset->value)->firstOrFail();
    expect($row->token_hash)->not->toContain($token)
        ->and((int) round(now()->diffInMinutes($row->expires_at)))->toBe(60);
});

it('shares the e-mail login mail budget (3 per address in 15 minutes)', function (): void {
    makeUser('reset-budget@example.test');

    foreach (range(1, 3) as $i) {
        Livewire::test(ForgotPassword::class)->set('email', 'reset-budget@example.test')->call('send')->assertHasNoErrors();
    }

    Livewire::test(ForgotPassword::class)->set('email', 'reset-budget@example.test')->call('send')->assertHasErrors('email');
});

it('opens the link, keeps a weak password from burning it, then saves the password and signs the person in', function (): void {
    $user = makeUser('reset-flow@example.test');
    $epoch = (int) $user->auth_epoch;
    $token = requestResetToken('reset-flow@example.test');

    $page = Livewire::test(ResetPassword::class)->call('open', $token)->assertSet('state', 'ready');

    // A weak password is refused BEFORE the link is used up.
    $page->set('password', 'Parole2024!')->set('password_confirmation', 'Parole2024!')->call('save')
        ->assertHasErrors(['password'])->assertSet('password', '');
    expect(LoginToken::query()->where('purpose', LoginTokenPurpose::PasswordReset->value)->whereNull('used_at')->count())->toBe(1);
    $this->assertGuest();

    $page->set('password', NEW_PASSWORD)->set('password_confirmation', NEW_PASSWORD)->call('save')
        ->assertHasNoErrors()->assertRedirect();

    $this->assertAuthenticatedAs($user);
    $user->refresh();
    expect($user->password_hash)->not->toBeNull()
        ->and($user->auth_epoch)->toBe($epoch + 1)
        ->and(session(StepUpService::LOGIN_KEY)['method'])->toBe('email_reset')
        ->and(AuditEntry::query()->platformChain()->where('action', 'account.password_reset')->count())->toBe(1)
        ->and(LoginToken::query()->where('purpose', LoginTokenPurpose::PasswordReset->value)->whereNull('used_at')->count())->toBe(0);

    Auth::guard('web')->logout();
    expect(app(PasswordAuthService::class)->attempt('reset-flow@example.test', NEW_PASSWORD, '192.0.2.4')->ok())->toBeTrue();
});

it('uses a link only once', function (): void {
    makeUser('reset-once@example.test');
    $token = requestResetToken('reset-once@example.test');

    Livewire::test(ResetPassword::class)->call('open', $token)
        ->set('password', NEW_PASSWORD)->set('password_confirmation', NEW_PASSWORD)->call('save')->assertRedirect();
    Auth::guard('web')->logout();
    session()->flush();

    Livewire::test(ResetPassword::class)->call('open', $token)->assertSet('state', 'invalid')
        ->assertSee(__('auth.password.reset_invalid'));
});

it('refuses an expired, a replaced and a made-up link with the same answer', function (): void {
    makeUser('reset-old@example.test');
    $first = requestResetToken('reset-old@example.test');
    $this->travel(16)->minutes(); // past the e-mail budget window
    $second = requestResetToken('reset-old@example.test');

    // The newer link ended the older one.
    Livewire::test(ResetPassword::class)->call('open', $first)->assertSet('state', 'invalid');
    Livewire::test(ResetPassword::class)->call('open', 'made-up-token')->assertSet('state', 'invalid');

    $this->travel(61)->minutes();
    Livewire::test(ResetPassword::class)->call('open', $second)->assertSet('state', 'invalid');
});

it('survives a reload (LV/RU toggle) through the session without the token', function (): void {
    makeUser('reset-reload@example.test');
    $token = requestResetToken('reset-reload@example.test');

    Livewire::test(ResetPassword::class)->call('open', $token)->assertSet('state', 'ready');
    // The reloaded page has no fragment any more.
    Livewire::test(ResetPassword::class)->call('open', '')->assertSet('state', 'ready');
});

it('never puts the token into the page, a URL or the component snapshot', function (): void {
    makeUser('reset-snapshot@example.test');
    $token = requestResetToken('reset-snapshot@example.test');

    $page = Livewire::test(ResetPassword::class)->call('open', $token);
    expect($page->html())->not->toContain($token)
        ->and(json_encode($page->snapshot))->not->toContain($token);

    $this->get('/login/reset')->assertOk()->assertSee('data-method="open"', false);
    $this->get('/login/reset/'.$token)->assertStatus(303)->assertRedirect('/login/reset');
});

it('signs the person in with remember-me as chosen on the reset page', function (bool $remember): void {
    makeUser('reset-remember-'.($remember ? 'y' : 'n').'@example.test');
    $token = requestResetToken('reset-remember-'.($remember ? 'y' : 'n').'@example.test');

    Livewire::test(ResetPassword::class)->call('open', $token)->set('remember', $remember)
        ->set('password', NEW_PASSWORD)->set('password_confirmation', NEW_PASSWORD)->call('save');

    expect(Cookie::hasQueued(RememberCookieGuard::COOKIE))->toBe($remember);
})->with([true, false]);

// ---- console ----

it('mails a new platform admin a "set your password" link and prints no token', function (): void {
    $this->artisan('majas:platform-admin', ['email' => 'owner-setup@example.test'])
        ->expectsOutputToContain('set the password was e-mailed')
        ->assertSuccessful();

    $admin = User::query()->where('email', 'owner-setup@example.test')->firstOrFail();
    Notification::assertSentTo($admin, PasswordResetLink::class, fn (PasswordResetLink $n): bool => $n->setup
        && $n->toMail($admin)->subject === __('mail.password.setup.subject'));
    expect(AuditEntry::query()->platformChain()->where('action', 'account.password_link_sent')->count())->toBe(1);

    // The link finishes the setup, verifies the e-mail and signs in.
    $token = null;
    Notification::assertSentTo($admin, PasswordResetLink::class, function (PasswordResetLink $n) use (&$token): bool {
        $token = explode('#t=', $n->url())[1];

        return true;
    });
    Livewire::test(ResetPassword::class)->call('open', (string) $token)->assertSet('setup', true)
        ->assertSee(__('auth.password.setup_title'))
        ->set('password', NEW_PASSWORD)->set('password_confirmation', NEW_PASSWORD)->call('save')->assertRedirect();
    expect($admin->refresh()->email_verified_at)->not->toBeNull()
        ->and($admin->platform_role)->toBe(PlatformRole::PlatformAdmin);
});

it('does not mail the link again when the platform admin already has a password', function (): void {
    $admin = makeUser('owner-haspw@example.test');
    $admin->forceFill(['password_hash' => app(PasswordHasher::class)->hash(NEW_PASSWORD)])->save();

    $this->artisan('majas:platform-admin', ['email' => 'owner-haspw@example.test'])->assertSuccessful();
    $this->artisan('majas:platform-admin', ['email' => 'owner-nolink@example.test', '--no-password-link' => true])->assertSuccessful();

    Notification::assertNotSentTo($admin, PasswordResetLink::class);
    Notification::assertNotSentTo(User::query()->where('email', 'owner-nolink@example.test')->firstOrFail(), PasswordResetLink::class);
});

it('sends a support link with majas:password-link and refuses unknown accounts', function (): void {
    $user = makeUser('support-link@example.test');

    $this->artisan('majas:password-link', ['email' => 'Support-Link@example.test'])->assertSuccessful();
    Notification::assertSentTo($user, PasswordResetLink::class);

    $this->artisan('majas:password-link', ['email' => 'nobody-here@example.test'])->assertFailed();
});
