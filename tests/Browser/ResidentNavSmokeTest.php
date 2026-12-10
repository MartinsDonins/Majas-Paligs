<?php

declare(strict_types=1);

/*
 * Bottom bar with every module on (parking, house news, heating, house requests): four items — Sākums · Stāvvieta · Ziņas · Vairāk —
 * at 320 / 360 / 390 px, LV and RU, with the root text at 200 % (and senior mode): no label clipped (no ellipsis), nothing scrolls
 * sideways, and Siltums and Māja are reachable from Vairāk.
 */
function navLabelsClipped(object $page): array
{
    return (array) $page->script('[...document.querySelectorAll("nav.fixed li a > span:last-child")].filter(s => s.scrollWidth > s.clientWidth + 1).map(s => s.textContent.trim())');
}

beforeEach(function (): void {
    $this->b = parkingHouse('nav-smoke');
    $this->b->forceFill(['settings' => $this->b->settings->with(['modules' => [
        'heating' => true, 'outages' => true, 'announcements' => true, 'calendar' => true, 'polls' => true, 'requests' => true,
    ]])])->save();
    $this->resident = parkingResident($this->b->refresh(), 1);
});

it('fits four items without clipping', function (string $locale, int $width, int $scale, string $density = 'normal'): void {
    $this->resident->forceFill(['locale' => $locale, 'text_size' => $density])->save();
    $this->actingAs($this->resident->refresh());

    $page = phone('/b/nav-smoke', warm: true);
    $page->resize($width, 720);
    if ($scale !== 100) {
        scaleRootText($page, $scale);
    }
    $page->wait(0.3);

    expect($page->script('document.querySelectorAll("nav.fixed li").length'))->toBe(4)
        ->and($page->script('[...document.querySelectorAll("nav.fixed li a")].map(a => new URL(a.href).pathname)'))
        ->toBe(['/b/nav-smoke', '/b/nav-smoke/parking', '/b/nav-smoke/info', '/b/nav-smoke/me'])
        ->and(navLabelsClipped($page))->toBe([]);
    assertNoHorizontalScroll($page, "nav {$locale} {$width} {$scale}");
    $page->assertNoJavaScriptErrors();
})->with([
    'lv 320' => ['lv', 320, 100],
    'ru 320' => ['ru', 320, 100],
    'lv 320 at 200 %' => ['lv', 320, 200],
    'ru 320 senior at 200 %' => ['ru', 320, 200, 'large'],
    'lv 360 at 200 %' => ['lv', 360, 200],
    'ru 360 at 200 %' => ['ru', 360, 200],
    'lv 390 at 200 %' => ['lv', 390, 200],
    'ru 390 at 200 %' => ['ru', 390, 200],
]);

it('reaches the module without a slot from Vairāk', function (): void {
    $this->actingAs($this->resident);

    $page = phone('/b/nav-smoke/me', warm: true);
    expect($page->script('[...document.querySelectorAll("[data-testid=more-sections] a")].map(a => new URL(a.href).pathname)'))
        ->toBe(['/b/nav-smoke/heating', '/b/nav-smoke/house']);
    $page->click('[data-testid="more-section-heating"]');
    waitUntil($page, 'location.pathname === "/b/nav-smoke/heating"');
    $page->assertNoJavaScriptErrors();
});
