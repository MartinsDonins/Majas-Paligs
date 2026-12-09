<?php

declare(strict_types=1);

use App\Auth\PasswordHasher;
use Illuminate\Support\Facades\Http;

/*
 * AUTH-007 / ADR 0009 in a real phone-sized Chromium: e-mail + password first (show / hide, remember), the other ways
 * in under "Citi veidi", and "Aizmirsu paroli" end to end through Mailpit (fragment link → new password → signed in).
 * Synthetic data only.
 */

/** The `/login/reset#t=…` path from the newest Mailpit message to $to. */
function mailpitResetPath(string $to, int $seconds = 15): string
{
    $deadline = microtime(true) + $seconds;
    do {
        $found = Http::timeout(5)->get(mailpitUrl().'/api/v1/search', ['query' => 'to:"'.$to.'"', 'limit' => 1])->json('messages.0.ID');
        if (is_string($found)) {
            $text = (string) Http::timeout(5)->get(mailpitUrl().'/api/v1/message/'.$found)->json('Text');
            if (preg_match('~/login/reset#t=[A-Za-z0-9_-]+~', $text, $m) === 1) {
                return $m[0];
            }
        }
        usleep(250_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException("No password link for {$to} in Mailpit.");
}

it('signs a resident in with e-mail + password on a phone, with show / hide and the other ways in below', function (): void {
    $b = makeBuilding('pw-smoke', 1, 1, open: true);
    $email = browserEmail('pw-resident');
    $user = makeUser($email);
    $user->forceFill(['password_hash' => app(PasswordHasher::class)->hash('zils kaķis skrien pa jumtu')])->save();
    member($user, $b, 1);

    $page = phone('/login', enforceCsp: true);
    recordCspViolations($page);
    $page->assertSee(__('auth.password.label'))
        ->assertSee(__('auth.other_ways'))
        ->assertSee(__('auth.email_code_way'))
        ->assertSee(__('auth.pin_way'))
        ->assertNoJavaScriptErrors();
    assertNoHorizontalScroll($page, '/login');

    $page->type('email', $email)->type('password', 'zils kaķis skrien pa jumtu');

    // Show / hide (CSP-safe Alpine): the field becomes text and back.
    expect($page->script("document.querySelector('#password').type"))->toBe('password');
    $page->click('[data-testid="password-toggle"]');
    waitUntil($page, "document.querySelector('#password').type === 'text'");
    expect($page->script("document.querySelector('[data-testid=\"password-toggle\"]').getAttribute('aria-pressed')"))->toBe('true');
    $page->click('[data-testid="password-toggle"]');
    waitUntil($page, "document.querySelector('#password').type === 'password'");

    $page->click('[data-testid="password-form"] button[type=submit]');
    waitUntil($page, "location.pathname === '/b/pw-smoke'", 15);
    $page->assertNoJavaScriptErrors();
    expect(cspViolations($page))->toBe([]);
});

it('answers a wrong password calmly and keeps the e-mail', function (): void {
    $email = browserEmail('pw-wrong');
    makeUser($email);

    $page = phone('/login');
    $page->type('email', $email)->type('password', 'not the right one at all');
    $page->click('[data-testid="password-form"] button[type=submit]');
    $page->waitForText(__('auth.password.failed'));

    expect($page->script("document.querySelector('#email').value"))->toBe($email)
        ->and($page->script("document.querySelector('#password').value"))->toBe('');
});

it('resets a forgotten password through the e-mailed fragment link and signs in', function (): void {
    useMailpit();
    $b = makeBuilding('pw-reset', 1, 1, open: true);
    $email = browserEmail('pw-forgot');
    member(makeUser($email), $b, 1);

    $page = phone('/login');
    $page->click('[data-testid="forgot-link"]');
    waitUntil($page, "location.pathname === '/login/forgot'");
    waitForBoot($page);
    $page->type('email', $email)->press(__('auth.password.forgot_send'));
    $page->waitForText(__('auth.email.sent_title'));

    $link = openWithFragment(mailpitResetPath($email));
    // The token left the address bar at once.
    waitUntil($link, "location.hash === '' && !!document.querySelector('[data-testid=\"reset-form\"]')", 10);
    $link->type('password', 'vecā liepa zied maijā')
        ->type('password_confirmation', 'vecā liepa zied maijā')
        ->press(__('auth.password.save_and_login'));

    waitUntil($link, "location.pathname === '/b/pw-reset'", 15);
    $link->assertNoJavaScriptErrors();
});
