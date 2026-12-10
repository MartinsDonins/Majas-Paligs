<?php

declare(strict_types=1);

/*
 * Round 5 adds "Māja" to the bottom nav. The bar keeps four items (App\Support\ResidentNav: two module slots in the
 * order Stāvvieta → Ziņas → Siltums → Māja), so "Māja" gets a slot in a house without parking; a parking house reaches
 * the round-5 modules from the Home card and from Vairāk → Sadaļas. Checked in RU (the longer language) at 360 and
 * 320 px: every label fits its slot (no ellipsis) and nothing scrolls sideways.
 */
function houseNavLabelsClipped(object $page): array
{
    return (array) $page->script('[...document.querySelectorAll("nav.fixed li a > span:last-child")].filter(s => s.scrollWidth > s.clientWidth + 1).map(s => s.textContent.trim())');
}

it('shows "Māja" as the fourth item without clipping in RU', function (int $width): void {
    $b = houseBuilding('nav-house-'.$width, 1, 3, ['heating' => true, 'outages' => true, 'requests' => true]);
    $resident = makeUser(null, ['locale' => 'ru']);
    member($resident, $b, 1);

    $this->actingAs($resident);
    $page = phone('/b/nav-house-'.$width, warm: true);
    $page->resize($width, 720);
    $page->wait(0.3);

    expect($page->script('document.querySelectorAll("nav.fixed li").length'))->toBe(4)
        ->and($page->script('!!document.querySelector("nav.fixed a[href$=\'/house\']")'))->toBeTrue()
        ->and(houseNavLabelsClipped($page))->toBe([]);
    assertNoHorizontalScroll($page, "nav-house {$width}");
    $page->assertNoJavaScriptErrors();
})->with(['360 px' => [360], '320 px' => [320]]);

it('keeps four items in a parking house and links the modules from Home and Vairāk instead', function (): void {
    $b = parkingHouse('nav-park', 2, true, 1, 3);
    $b->forceFill(['settings' => $b->settings->with(['modules' => ['heating' => true, 'outages' => true, 'requests' => true]])])->save();
    $resident = makeUser(null, ['locale' => 'ru']);
    member($resident, $b, 1);

    $this->actingAs($resident);
    $page = phone('/b/nav-park', warm: true);
    $page->resize(360, 720);
    $page->wait(0.3);

    expect($page->script('document.querySelectorAll("nav.fixed li").length'))->toBe(4)
        ->and($page->script('!!document.querySelector("nav.fixed a[href$=\'/house\']")'))->toBeFalse()
        ->and($page->script('!!document.querySelector("[data-testid=home-house-card] a[href$=\'/requests\']")'))->toBeTrue();
    assertNoHorizontalScroll($page, 'nav-park 360');
    $page->assertNoJavaScriptErrors();

    openPath($page, '/b/nav-park/me');
    expect($page->script('!!document.querySelector("[data-testid=more-section-house][href$=\'/house\']")'))->toBeTrue();
});
