<?php

declare(strict_types=1);

use App\Models\HouseRequest;
use App\Services\House\HousePhotoStore;
use App\Services\House\HouseRequestService;

/*
 * Round 5 "Pieteikumi pārvaldniekam" in real Chromium (real Vite build, CSP Livewire/Alpine ENFORCED like a phone):
 * a resident files a lift request with a canvas-converted photo through the form; a neighbour presses
 * "Arī mani skar" and sees the apartment count — never the reporter's note. No CSP violation, no JS error, no
 * sideways scroll at 320 px with the "Māja" bottom-nav item (the five-item case: HouseNavSmokeTest). Synthetic data only.
 */
beforeEach(function (): void {
    $this->b = houseBuilding('house-smoke', 1, 3);
    $this->resident = makeUser();
    member($this->resident, $this->b, 1);
    $this->neighbour = makeUser();
    member($this->neighbour, $this->b, 6);
});

it('files a request with a photo through the form', function (): void {
    $png = storage_path('framework/testing-house-request.png');
    $image = imagecreatetruecolor(2000, 1000);
    imagefilledrectangle($image, 0, 0, 1999, 999, (int) imagecolorallocate($image, 40, 110, 160));
    imagepng($image, $png);

    $this->actingAs($this->resident);
    $page = phone('/b/house-smoke/requests', enforceCsp: true, warm: true);
    recordCspViolations($page);
    $page->waitForText(__('house.request.title'));

    $page->click('[data-testid="request-new"]')->waitForText(__('house.request.category'));
    $page->click('[data-testid="category-lift"]');
    waitUntil($page, '!!document.querySelector("input[name=category][value=lift]:checked")');
    $page->type('request-details', 'Lifts apstājas starp stāviem');
    $page->attach('[data-testid="photo-file"]', $png);
    $page->waitForText(__('house.photo.ready'));
    $page->click('[data-testid="request-submit"]')->waitForText(__('house.request.thanks'));

    $request = inBuilding($this->b, fn () => HouseRequest::query()->sole());
    expect($request->category->value)->toBe('lift')
        ->and($request->details)->toBe('Lifts apstājas starp stāviem')
        ->and($request->photo_path)->not->toBeNull();
    $stored = (string) HousePhotoStore::disk()->get((string) $request->photo_path);
    [$width] = getimagesizefromstring($stored) ?: [0];
    expect(substr($stored, 0, 3))->toBe("\xFF\xD8\xFF")->and($width)->toBeLessThanOrEqual(1600);

    expect(cspViolations($page))->toBe([]);
    $page->assertNoJavaScriptErrors();
});

it('lets a neighbour press "Arī mani skar" and shows only the apartment count', function (): void {
    inBuilding($this->b, fn () => app(HouseRequestService::class)->create($this->resident, apartment($this->b, 1), [
        'category' => 'lighting', 'place' => 'stairs', 'floor' => 2, 'details' => 'Privāta piezīme par spuldzi',
    ]));

    $this->actingAs($this->neighbour);
    $page = phone('/b/house-smoke/requests', enforceCsp: true, warm: true);
    recordCspViolations($page);
    $page->waitForText(__('enum.house_category.lighting'));
    $page->assertSee('Skar 1 dzīvokli.')->assertDontSee('Privāta piezīme');

    $page->click(__('house.request.support'))->waitForText(__('house.request.supported'));
    $page->assertSee('Skar 2 dzīvokļus.');

    // 320 px with the "Māja" nav item: no sideways scroll.
    $page->resize(320, 720);
    assertNoHorizontalScroll($page, 'requests 320');

    expect(cspViolations($page))->toBe([]);
    $page->assertNoJavaScriptErrors();
});
