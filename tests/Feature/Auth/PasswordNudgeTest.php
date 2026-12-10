<?php

declare(strict_types=1);

use App\Auth\PasswordHasher;
use App\Auth\PasswordNudge;
use App\Gdpr\AccountEraser;
use App\Gdpr\GdprExporter;
use App\Livewire\Auth\EmailLogin;
use App\Models\User;
use App\Notifications\MagicLoginLink;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * AUTH-008 (R5): after a login without a password, an account that could use one (verified e-mail, no password) sees
 * one dismissible nudge "Iestatiet paroli, lai turpmāk ieietu ātrāk" → "Ieeja un drošība"; "Nerādīt vairs" is
 * remembered for the account.
 */
beforeEach(function (): void {
    Notification::fake();
    $this->house = makeBuilding('nudge-house', 1, 2, open: true);
});

/** Sign in through the real e-mail code flow (LoginCompleter, method email_code). */
function nudgeCodeLogin(string $email): void
{
    Livewire::test(EmailLogin::class)->set('email', $email)->call('send');
    $code = null;
    Notification::assertSentTo(User::query()->where('email', $email)->get(), MagicLoginLink::class, function (MagicLoginLink $n) use (&$code): bool {
        $code = $n->code();

        return true;
    });
    test()->post('/login/code', ['email' => $email, 'code' => $code])->assertRedirect();
}

it('nudges an account without a password after an e-mail code login, once, until dismissed', function (): void {
    $user = makeUser('nudge@example.test');
    member($user, $this->house, 1);

    nudgeCodeLogin('nudge@example.test');
    $this->assertAuthenticatedAs($user);

    $this->get('/b/nudge-house')->assertOk()
        ->assertSee('data-testid="password-nudge"', false)
        ->assertSee(__('me.password_nudge.title'))
        ->assertSee(route('me.security'), false);

    // Not on the page it points to.
    $this->get('/me/security')->assertOk()->assertDontSee('data-testid="password-nudge"', false);

    // "Nerādīt vairs": back to the same page, remembered for the account.
    $this->post(route('me.password_nudge.dismiss'), ['return' => '/b/nudge-house'])->assertRedirect('/b/nudge-house');
    expect($user->refresh()->password_nudge_dismissed_at)->not->toBeNull();
    $this->get('/b/nudge-house')->assertOk()->assertDontSee('data-testid="password-nudge"', false);

    // A later login on any device does not bring it back.
    auth()->logout();
    $this->flushSession();
    nudgeCodeLogin('nudge@example.test');
    $this->get('/b/nudge-house')->assertOk()->assertDontSee('data-testid="password-nudge"', false);
});

it('shows the nudge in Russian for a Russian-speaking resident', function (): void {
    $user = makeUser('nudge-ru@example.test', ['locale' => 'ru']);
    member($user, $this->house, 1);
    $this->actingAs($user)->withSession([PasswordNudge::SESSION_KEY => $user->id]);

    $this->get('/b/nudge-house')->assertOk()
        ->assertSee('Задайте пароль, чтобы входить быстрее')
        ->assertSee('Больше не показывать');
});

it('does not nudge after a password login or when a password is set', function (): void {
    $user = makeUser('nudge-pw@example.test', ['email_verified_at' => now()]);
    $user->forceFill(['password_hash' => app(PasswordHasher::class)->hash('zils kaķis skrien pa jumtu'), 'password_set_at' => now()])->save();
    member($user, $this->house, 1);

    $this->post('/login/password', ['email' => 'nudge-pw@example.test', 'password' => 'zils kaķis skrien pa jumtu', 'remember' => '0'])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect(session(PasswordNudge::SESSION_KEY))->toBeNull();
    $this->get('/b/nudge-house')->assertOk()->assertDontSee('data-testid="password-nudge"', false);

    // An e-mail code login of the same account (it already has a password) does not nudge either.
    auth()->logout();
    $this->flushSession();
    nudgeCodeLogin('nudge-pw@example.test');
    $this->get('/b/nudge-house')->assertOk()->assertDontSee('data-testid="password-nudge"', false);
});

it('never nudges an account that cannot have a password (no verified e-mail, e.g. PIN only)', function (): void {
    $pinOnly = User::query()->create(['locale' => 'lv']);
    $unverified = makeUser('nudge-unverified@example.test');
    $unverified->forceFill(['email_verified_at' => null])->save();

    PasswordNudge::afterLogin($pinOnly, 'pin');
    expect(PasswordNudge::visible($pinOnly))->toBeFalse();

    PasswordNudge::afterLogin($unverified, 'passkey');
    expect(PasswordNudge::visible($unverified))->toBeFalse();
});

it('ends the nudge as soon as a password is set', function (): void {
    $user = makeUser('nudge-set@example.test', ['email_verified_at' => now()]);
    $this->actingAs($user);
    PasswordNudge::afterLogin($user, 'passkey');
    expect(PasswordNudge::visible($user))->toBeTrue();

    $user->forceFill(['password_hash' => app(PasswordHasher::class)->hash('zils kaķis skrien pa jumtu'), 'password_set_at' => now()])->save();
    expect(PasswordNudge::visible($user->refresh()))->toBeFalse();
});

it('keeps the dismissal in the GDPR export and clears it on erasure', function (): void {
    $user = makeUser('nudge-gdpr@example.test', ['email_verified_at' => now()]);
    PasswordNudge::dismiss($user);

    $export = (new GdprExporter('nudge-test'))->collect($user->refresh());
    expect($export['account']['password_nudge_dismissed_at'])->not->toBeNull();

    app(AccountEraser::class)->erase($user);
    expect(User::withTrashed()->findOrFail($user->id)->password_nudge_dismissed_at)->toBeNull();
});

it('only accepts the dismissal from a signed-in user with a CSRF token', function (): void {
    $this->post(route('me.password_nudge.dismiss'))->assertRedirect(route('login'));
});
