<?php

declare(strict_types=1);

use App\Models\NotificationPreference;
use App\Models\PollVote;
use App\Services\Comms\HouseEventService;

/*
 * Round 5 house communication in a real Chromium at phone width, one case per module (INFO-004 board, INFO-006
 * calendar, INFO-010 polls, UI-006 push settings) plus RU: the "Ziņas" item, the pinned announcement marked "Jauns"
 * until opened, the calendar, a one-tap poll answer with counts and the "nav oficiāls balsojums" label, and "Ziņas
 * telefonā" — over plain http the service worker is not registered, so the page explains that this browser cannot
 * receive messages instead of asking for a permission; categories still save. 320 px without sideways scroll, no
 * JavaScript errors, enforced CSP on the board. Synthetic data only.
 */

beforeEach(function (): void {
    useVapid();
    $this->b = commsHouse('comms-smoke');
    $this->admin = commsAdmin($this->b);
    $this->announcement = postAnnouncement($this->b, $this->admin, ['pinned' => true]);
    $this->poll = makePoll($this->b, $this->admin);
    inBuilding($this->b, fn () => app(HouseEventService::class)->save($this->admin, [
        'kind' => 'maintenance', 'section_id' => null,
        'title_lv' => 'Ūdens skaitītāju pārbaude', 'title_ru' => 'Проверка счётчиков воды',
        'starts_at' => now('Europe/Riga')->addDays(3)->setTime(10, 0)->format('Y-m-d H:i:s'), 'remind_minutes' => 0,
    ]));
    $this->resident = makeUser('comms-smoke-resident@example.test');
    member($this->resident, $this->b, 2);
    $this->actingAs($this->resident);
});

it('board: Home card, the "Ziņas" item, a new pinned notice and its detail (enforced CSP)', function (): void {
    $page = phone('/b/comms-smoke', enforceCsp: true, warm: true);
    recordCspViolations($page);

    $page->assertPresent('[data-testid="comms-home"]')->assertSee('Ūdens atslēgums otrdien')->assertSee('Ūdens skaitītāju pārbaude');
    $page->click('nav a[href$="/b/comms-smoke/info"]');
    waitUntil($page, "location.pathname === '/b/comms-smoke/info'");
    waitForBoot($page);
    recordCspViolations($page);
    $page->assertPresent('[data-testid="comms-tabs"]')->assertPresent('[data-testid="new-mark"]')->assertPresent('[data-testid="welcome-card"]');

    $page->click('[data-testid="announcement-'.$this->announcement->id.'"]');
    waitUntil($page, "!!document.querySelector('[data-testid=\"announcement-detail\"]')");
    $page->assertSee('Otrdien no 9 līdz 13')->assertNotPresent('[data-testid="read-count"]');

    $page->resize(320, 720);
    assertNoHorizontalScroll($page, 'announcement');
    openPath($page, '/b/comms-smoke/info');
    assertNoHorizontalScroll($page, 'board');
    $page->assertNotPresent('[data-testid="new-mark"]')->assertNoJavaScriptErrors();
    expect(cspViolations($page))->toBe([]);
});

it('calendar: the upcoming visit, at 320 px', function (): void {
    $page = phone('/b/comms-smoke/calendar', warm: true);

    $page->assertPresent('[data-testid="calendar-days"]')->assertSee('Ūdens skaitītāju pārbaude');
    $page->resize(320, 720);
    assertNoHorizontalScroll($page, 'calendar');
    $page->assertNoJavaScriptErrors();
});

it('polls: one tap answers for the apartment and shows the counts', function (): void {
    $page = phone('/b/comms-smoke/polls/'.$this->poll->id, warm: true);

    $page->assertPresent('[data-testid="not-official"]')->assertNotPresent('[data-testid="poll-results"]');
    $page->click('[data-testid="option-1"]');
    waitUntil($page, "!!document.querySelector('[data-testid=\"poll-results\"]')");
    $page->assertPresent('[data-testid="poll-thanks"]');
    expect(inBuilding($this->b, fn () => PollVote::query()->where('poll_id', $this->poll->id)->count()))->toBe(1);

    $page->resize(320, 720);
    assertNoHorizontalScroll($page, 'poll');
    $page->assertNoJavaScriptErrors();
});

it('push settings: no permission prompt over http, categories still save', function (): void {
    $page = phone('/b/comms-smoke/notifications', warm: true);

    waitUntil($page, "!!document.querySelector('[data-testid=\"push-unsupported\"]') && document.querySelector('[data-testid=\"push-unsupported\"]').offsetParent !== null");
    expect($page->script("document.querySelector('[data-testid=\"push-on\"]').offsetParent === null && document.querySelector('[data-testid=\"push-enable\"]').offsetParent === null"))->toBeTrue();
    $page->click('[data-testid="cat-meeting"]');
    $page->click('[data-testid="prefs-save"]');
    waitUntil($page, "!!document.querySelector('[data-testid=\"prefs-status\"]')");
    expect(NotificationPreference::query()->find($this->resident->id)?->categories)->toBe(['meeting']);

    $page->resize(320, 720);
    assertNoHorizontalScroll($page, 'notifications');
    $page->assertNoJavaScriptErrors();
});

it('shows the board and the poll label in Russian', function (): void {
    $this->resident->forceFill(['locale' => 'ru'])->save();
    $page = phone('/b/comms-smoke/info', locale: 'ru-RU', warm: true);

    $page->assertSee('Доска объявлений')->assertSee('Отключение воды во вторник')->assertSee('Новым соседям');
    openPath($page, '/b/comms-smoke/polls/'.$this->poll->id);
    $page->assertSee('Не официальное голосование — официально голосуют в BIS');
    $page->resize(320, 720);
    assertNoHorizontalScroll($page, 'ru poll');
    $page->assertNoJavaScriptErrors();
});
