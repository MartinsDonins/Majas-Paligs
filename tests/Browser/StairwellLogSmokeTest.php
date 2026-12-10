<?php

declare(strict_types=1);

use App\Models\StairwellLogEntry;

/*
 * Round 5 "Kāpņu telpas žurnāls" in real Chromium (CSP enforced): choosing "Kods uzrakstīts uz sienas" hides the
 * note and the photo and shows the "never write the code" warning; the entry is saved without any text and appears
 * in the stairwell's open list. No CSP violation, no JS error, no sideways scroll at 320 px.
 */
it('records "code on the wall" without text and lists it for the stairwell', function (): void {
    $b = houseBuilding('log-smoke', 1, 3);
    $resident = makeUser();
    member($resident, $b, 2);

    $this->actingAs($resident);
    $page = phone('/b/log-smoke/log', enforceCsp: true, warm: true);
    recordCspViolations($page);
    $page->waitForText(__('house.log.title'));
    $page->assertSee(__('house.log.empty'));

    $page->click('[data-testid="log-new"]')->waitForText(__('house.log.kind'));
    $page->assertSee(__('house.photo.label'));
    $page->click('[data-testid="kind-code_on_wall"]')->waitForText(__('house.log.code_title'));
    waitUntil($page, '!document.getElementById("log-details") && !document.querySelector("[data-testid=photo-file]")');
    $page->type('log-floor', '3');
    $page->click('[data-testid="log-submit"]')->waitForText(__('house.log.thanks'));

    $entry = inBuilding($b, fn () => StairwellLogEntry::query()->sole());
    expect($entry->kind->value)->toBe('code_on_wall')->and($entry->details)->toBeNull()->and($entry->photo_path)->toBeNull()->and($entry->floor)->toBe(3);
    $page->assertSee(__('enum.log_kind.code_on_wall'));

    $page->resize(320, 720);
    assertNoHorizontalScroll($page, 'log 320');
    expect(cspViolations($page))->toBe([]);
    $page->assertNoJavaScriptErrors();
});
