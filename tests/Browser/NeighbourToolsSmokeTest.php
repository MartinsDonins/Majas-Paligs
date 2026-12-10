<?php

declare(strict_types=1);

use App\Models\GuestPass;
use App\Models\ParkingReport;
use Database\Seeders\LegalNoticeSeeder;

/*
 * Round 5 (PARK-020…022) in real Chromium with the app's CSP enforced, on a phone: "Paziņot auto īpašniekam" (reason
 * chip → "Paziņojums nosūtīts"), "Ziņot par pārkāpumu" (category chip → neutral thanks) and "Viesa caurlaide" (issue →
 * "Atrodi caurlaidi" answers "Ir viesa caurlaide (līdz HH:MM)") — no plate in any Livewire snapshot, no horizontal
 * scroll. Synthetic plates only.
 */
beforeEach(function (): void {
    (new LegalNoticeSeeder)->run();
    $this->b = neighbourFeatures(parkingHouse('r5-park'), ['owner_notice', 'problem_reports', 'guest_passes']);
    $this->officer = parkingOfficer($this->b, browserEmail('r5-officer'));
    $this->resident = parkingResident($this->b, 1);
    permittedVehicle($this->b, 9, 'AB1234', $this->officer);
});

function r5SnapshotsContain(object $page, string $needle): bool
{
    return (bool) $page->script('[...document.querySelectorAll("[wire\\\\:snapshot]")].some(e => e.getAttribute("wire:snapshot").toUpperCase().replace(/[\\s-]/g, "").includes("'.$needle.'"))');
}

it('notifies a car owner and reports a problem from the lookup page links', function (): void {
    $this->actingAs($this->resident);
    $page = phone('/b/r5-park/parking', enforceCsp: true);
    recordCspViolations($page);
    $page->waitForText(__('neighbours.notify.title'));
    $page->assertSee(__('neighbours.report.title'))->assertSee(__('neighbours.pass.title'));

    $page->click('[data-testid="neighbour-links"] a[href$="/parking/notify"]')->waitForText(__('neighbours.notify.reason'));
    $page->click('[data-reason="lights"]');
    waitUntil($page, 'document.querySelector("[data-reason=lights]").getAttribute("aria-pressed") === "true"');
    $page->type('notify-plate', 'ab-1234')->click('form[data-method=send] button[type=submit]')->waitForText(__('neighbours.notify.sent'));
    $page->assertNoJavaScriptErrors();
    expect(r5SnapshotsContain($page, 'AB1234'))->toBeFalse();
    assertNoHorizontalScroll($page, 'owner notice');

    $page = phone('/b/r5-park/parking/report', enforceCsp: true);
    recordCspViolations($page);
    $page->waitForText(__('neighbours.report.category'));
    $page->click('[data-category="no_permit"]');
    waitUntil($page, 'document.querySelector("[data-category=no_permit]").getAttribute("aria-pressed") === "true"');
    $page->type('report-plate', 'xy 9876')->click('form[data-method=submit] button[type=submit]')->waitForText(__('neighbours.report.thanks'));
    $page->assertNoJavaScriptErrors();
    expect(r5SnapshotsContain($page, 'XY9876'))->toBeFalse()
        ->and(cspViolations($page))->toBe([]);
    assertNoHorizontalScroll($page, 'problem report');

    expect(inBuilding($this->b, fn () => ParkingReport::query()->count()))->toBe(2);
});

it('issues a guest pass that the lookup then answers with its end time', function (): void {
    $this->actingAs($this->resident);
    $page = phone('/b/r5-park/parking/guest-passes', enforceCsp: true);
    recordCspViolations($page);
    $page->waitForText(__('neighbours.pass.new'));

    $page->click('[data-hours="12"]');
    waitUntil($page, 'document.querySelector("[data-hours=\'12\']").getAttribute("aria-pressed") === "true"');
    $page->type('pass-plate', 'gh 4321')->click('form[data-method=issue] button[type=submit]')->waitForText(__('neighbours.pass.issued'));
    $page->assertNoJavaScriptErrors();
    assertNoHorizontalScroll($page, 'guest pass');

    $until = inBuilding($this->b, fn () => GuestPass::query()->sole()->ends_at->timezone('Europe/Riga')->format('H:i'));
    $other = parkingResident($this->b, 2);
    $this->actingAs($other);
    $page = phone('/b/r5-park/parking', enforceCsp: true);
    $page->waitForText(__('parking.lookup.question'));
    $page->type('lookup-plate', 'GH4321')->click('form[data-method=check] button[type=submit]')
        ->waitForText(__('neighbours.lookup.guest_pass', ['time' => $until]));
    $page->assertNoJavaScriptErrors();
    expect(r5SnapshotsContain($page, 'GH4321'))->toBeFalse()
        ->and(cspViolations($page))->toBe([]);
});
