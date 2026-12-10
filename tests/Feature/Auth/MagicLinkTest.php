<?php

declare(strict_types=1);

use App\Livewire\Auth\EmailLogin;
use App\Models\LoginToken;
use App\Models\User;
use App\Notifications\MagicLoginLink;
use App\Notifications\NoAccountNotice;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

function sentLink(): MagicLoginLink
{
    $sent = null;
    Notification::assertSentTo(User::query()->whereNotNull('email')->get(), MagicLoginLink::class, function (MagicLoginLink $n) use (&$sent): bool {
        $sent = $n;

        return true;
    });

    return $sent;
}

beforeEach(fn () => Notification::fake());

it('puts the token in the URL fragment, never in a query or path', function (): void {
    makeUser('anna@example.test');
    Livewire::test(EmailLogin::class)->set('email', 'anna@example.test')->call('send')->assertSet('sent', true);

    $url = sentLink()->url();

    expect($url)->toContain('/login/confirm#t=')
        ->and(parse_url($url, PHP_URL_QUERY))->toBeNull()
        ->and(parse_url($url, PHP_URL_PATH))->toBe('/login/confirm');
});

it('does not consume the token on GET, consumes it once on POST', function (): void {
    $user = makeUser('anna@example.test');
    Livewire::test(EmailLogin::class)->set('email', 'anna@example.test')->call('send');
    $token = substr(sentLink()->url(), strpos(sentLink()->url(), '#t=') + 3);

    $this->get('/login/confirm')->assertOk()->assertSee(__('auth.confirm.title'));
    expect(LoginToken::query()->whereNull('used_at')->count())->toBe(1);

    $this->post('/login/confirm', ['t' => $token])->assertRedirect(route('home.redirect'));
    $this->assertAuthenticatedAs($user);

    auth()->logout();
    $this->post('/login/confirm', ['t' => $token])->assertRedirect(route('login.email'));
    $this->assertGuest();
});

it('expires tokens after 15 minutes', function (): void {
    makeUser('anna@example.test');
    Livewire::test(EmailLogin::class)->set('email', 'anna@example.test')->call('send');
    $token = substr(sentLink()->url(), strpos(sentLink()->url(), '#t=') + 3);

    $this->travel(16)->minutes();

    $this->post('/login/confirm', ['t' => $token])->assertRedirect(route('login.email'));
    $this->assertGuest();
});

it('answers unknown e-mails identically and mails them only a no-account notice', function (): void {
    makeUser('anna@example.test');
    $users = User::query()->count();

    $known = Livewire::test(EmailLogin::class)->set('email', 'anna@example.test')->call('send');
    $unknown = Livewire::test(EmailLogin::class)->set('email', 'nobody@example.test')->call('send');

    $strip = fn (string $html) => preg_replace(['/wire:snapshot="[^"]*"/', '/wire:id="[^"]*"/', '/(anna|nobody)@example\.test/'], '', $html);

    // The person at the keyboard learns nothing: the same screen for both addresses (no account enumeration).
    expect($strip($known->html()))->toBe($strip($unknown->html()));
    Notification::assertSentTimes(MagicLoginLink::class, 1);

    // The MAILBOX of the unknown address learns how to join — no account, no token, no link that signs anyone in.
    Notification::assertSentOnDemand(NoAccountNotice::class, function (NoAccountNotice $n, array $channels, object $notifiable): bool {
        $mail = $n->toMail($notifiable);
        $text = implode("\n", [...$mail->introLines, ...$mail->outroLines]);

        return $notifiable->routes['mail'] === 'nobody@example.test'
            && $mail->actionUrl === url('/join')
            && ! str_contains($text, '#t=') && preg_match('/\d{3} ?\d{3}/', $text) !== 1;
    });
    Notification::assertSentOnDemandTimes(NoAccountNotice::class, 1);
    expect(User::query()->count())->toBe($users)
        ->and(LoginToken::query()->count())->toBe(1);
});

it('sends the no-account notice under the same per-address budget as a login link', function (): void {
    for ($i = 0; $i < 4; $i++) {
        Livewire::test(EmailLogin::class)->set('email', 'nobody@example.test')->call('send');
    }

    Notification::assertSentOnDemandTimes(NoAccountNotice::class, 3);
});

it('writes the no-account notice in the language of the login page', function (): void {
    app()->setLocale('ru');
    Livewire::test(EmailLogin::class)->set('email', 'nobody@example.test')->call('send');

    Notification::assertSentOnDemand(NoAccountNotice::class, fn (NoAccountNotice $n): bool => $n->locale === 'ru');
});

it('throttles 3 requests per 15 minutes per e-mail', function (): void {
    makeUser('anna@example.test');

    for ($i = 0; $i < 3; $i++) {
        Livewire::test(EmailLogin::class)->set('email', 'anna@example.test')->call('send')->assertHasNoErrors();
    }

    Livewire::test(EmailLogin::class)->set('email', 'anna@example.test')->call('send')->assertHasErrors('email');
    Notification::assertSentTimes(MagicLoginLink::class, 3);
});

it('answers a legacy path token with 303 to the bare route without echoing it', function (): void {
    $this->get('/login/confirm/SECRET-TOKEN-VALUE')
        ->assertStatus(303)
        ->assertRedirect('/login/confirm');

    $this->get('/login/confirm?t=SECRET-TOKEN-VALUE')->assertStatus(303)->assertHeader('Location', url('/login/confirm'));
});
