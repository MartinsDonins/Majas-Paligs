<?php

declare(strict_types=1);

use App\Models\User;

/*
 * AUTH-008 in a real Chromium: after an e-mail code login an account without a password sees ONE calm banner
 * "Iestatiet paroli, lai turpmāk ieietu ātrāk" (link to Ieeja un drošība) that fits a 390 px phone; "Nerādīt vairs"
 * hides it and the choice survives a reload. Synthetic data only.
 */
it('shows the set-a-password banner once after a code login and remembers "Nerādīt vairs"', function (): void {
    useMailpit();
    $b = makeBuilding('nudge-smoke', 1, 1, open: true);
    $email = browserEmail('nudge-resident');
    $resident = makeUser($email);
    member($resident, $b, 1);
    expect($resident->password)->toBeNull();

    $page = phone('/login/email')->assertPathIs('/login/email');
    $page->resize(390, 844);
    $page->type('email', $email)
        ->press(__('auth.email.send'))
        ->waitForText(__('auth.email.sent_title'));
    $page->type('code', mailpitCode($email))
        ->press(__('auth.login'));
    waitUntil($page, "location.pathname.startsWith('/b/')", 10);

    $visible = "(() => { const n = document.querySelector('[data-testid=\"password-nudge\"]'); return !!n && n.offsetParent !== null; })()";
    waitUntil($page, $visible, 5);
    $page->assertSee(__('me.password_nudge.title'))->assertNoJavaScriptErrors();
    expect($page->script("document.querySelector('[data-testid=\"password-nudge-set\"]').getAttribute('href')"))->toEndWith('/me/security#pw-h');
    assertNoHorizontalScroll($page, 'password nudge @ 390px');
    $page->screenshot(filename: 'r5-password-nudge-390');

    // "Nerādīt vairs": back on the same page without the banner, and it stays away after a reload.
    $path = (string) $page->script('location.pathname');
    $page->click('[data-testid="password-nudge-dismiss"]');
    waitUntil($page, "!document.querySelector('[data-testid=\"password-nudge\"]') && location.pathname === '{$path}'", 10);
    openPath($page, $path);
    expect((bool) $page->script("!!document.querySelector('[data-testid=\"password-nudge\"]')"))->toBeFalse();

    expect(User::query()->find($resident->id)?->password_nudge_dismissed_at)->not->toBeNull();
});
