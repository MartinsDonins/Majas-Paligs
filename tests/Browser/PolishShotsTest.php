<?php

declare(strict_types=1);

use App\Enums\BuildingRoleType;
use App\Enums\PermitType;
use App\Models\ParkingLot;
use App\Services\Parking\PermitService;
use Carbon\CarbonImmutable;
use Database\Seeders\LegalNoticeSeeder;

/*
 * R5 polish (UI-013): the admin panel on a phone (360 / 390 px, LV and RU) and the resident screens at 390 / 1440 px.
 * The owner saw on a phone: the admin top bar ~16 px wider than the screen with the avatar / user menu off-screen (LV)
 * or half-clipped (RU), the top bar on two rows, truncated sidebar labels in the drawer ("Caurlaižu saraksta imp…"),
 * and the permit table scrolling sideways for "Dzīvoklis" with an empty band above the search. Full-page screenshots
 * go to tests/Browser/Screenshots/r5-*.png (git-ignored; copied to storage/app/prodlike/r5-shots for the review).
 * Synthetic data only.
 */
beforeEach(function (): void {
    (new LegalNoticeSeeder)->run();
    $this->b = parkingHouse('polish-house');
    $this->b->forceFill(['settings' => $this->b->settings->with(['modules' => ['heating' => true, 'outages' => true, 'parking' => true]])])->save();
    inBuilding($this->b, fn () => ParkingLot::query()->create(['name' => 'Pagalms']));
    $this->admin = parkingResident($this->b, 1);
    $this->admin->forceFill(['email' => browserEmail('polish-admin')])->save();
    grantRole($this->admin, $this->b, BuildingRoleType::BuildingAdmin);
    residentReports($this->b, 2, 'cold');

    $officer = parkingOfficer($this->b);
    $vehicle = activeVehicle($this->b, 1, 'AB1234', $officer);
    inBuilding($this->b, function () use ($officer, $vehicle): void {
        $permits = app(PermitService::class);
        $today = CarbonImmutable::now('Europe/Riga')->startOfDay();
        $permits->issue($officer, apartment($this->b, 1), 'P-0101', PermitType::Main, $vehicle, $today, $today->addYear());
        $permits->issue($officer, apartment($this->b, 1), 'V-0101', PermitType::Guest, null, $today, $today->addYear());
        $permits->issue($officer, apartment($this->b, 5), 'V-0105', PermitType::Guest, null, $today, $today->addDays(20));
    });
});

/**
 * Problems with the Filament top bar: an element outside the screen, the user menu (avatar) not fully visible, or the
 * bar taller than ONE row (a single row is ~56–64 px; two rows were ~110 px). Empty list = fits.
 *
 * @return list<string>
 */
function adminTopBarProblems(object $page, string $label): array
{
    $report = $page->script(<<<'JS'
        (() => {
            const w = document.documentElement.clientWidth;
            const bar = document.querySelector('.fi-topbar');
            const trigger = document.querySelector('.fi-user-menu-trigger');
            const r = trigger ? trigger.getBoundingClientRect() : null;
            const out = bar ? [...bar.querySelectorAll('*')].filter(e => { const b = e.getBoundingClientRect(); return b.width > 0 && (b.right > w + 1 || b.left < -1); })
                .slice(0, 4).map(e => e.tagName.toLowerCase() + '.' + String(e.className).trim().split(/\s+/).slice(0, 2).join('.') + '→' + Math.round(e.getBoundingClientRect().right)) : ['no top bar'];
            return {
                height: bar ? Math.round(bar.getBoundingClientRect().height) : 0,
                menu: r ? { left: Math.round(r.left), right: Math.round(r.right) } : null,
                width: w,
                out: out.join(' | '),
            };
        })()
        JS);

    $problems = [];
    if ($report['out'] !== '') {
        $problems[] = "{$label}: top bar elements outside the {$report['width']} px screen: {$report['out']}";
    }
    if ($report['menu'] === null) {
        $problems[] = "{$label}: no user menu";
    } elseif ($report['menu']['right'] > $report['width'] || $report['menu']['left'] < 0) {
        $problems[] = "{$label}: user menu clipped ({$report['menu']['left']}–{$report['menu']['right']} of {$report['width']} px)";
    }
    if ($report['height'] > 72) {
        $problems[] = "{$label}: top bar is {$report['height']} px high (two rows)";
    }

    return $problems;
}

dataset('phone widths', [
    '360' => [360, 760],
    '390' => [390, 844],
]);

dataset('admin locales', ['lv', 'ru']);

it('fits the admin top bar, the drawer labels and the permit register on a phone', function (string $locale, int $width, int $height): void {
    $this->admin->forceFill(['locale' => $locale])->save();
    $this->actingAs($this->admin);
    steppedUp($this->admin, 'totp');
    $problems = [];

    $page = phone('/admin/b/polish-house', warm: true);
    $page->resize($width, $height);
    $page->wait(0.4);
    $page->screenshot(filename: "r5-admin-dashboard-{$locale}-{$width}");
    $page->assertNoJavaScriptErrors();
    assertNoHorizontalScroll($page, "admin dashboard {$locale} @ {$width}px");
    $problems = [...$problems, ...adminTopBarProblems($page, "dashboard {$locale} @ {$width}px")];

    // The drawer: every label readable in full (wraps instead of "Caurlaižu saraksta imp…").
    expect((bool) $page->script("!!document.querySelector('.fi-topbar-open-sidebar-btn')"))->toBeTrue('no drawer button');
    $page->script("document.querySelector('.fi-topbar-open-sidebar-btn').click()");
    waitUntil($page, "document.querySelector('.fi-sidebar')?.classList.contains('fi-sidebar-open')");
    $page->wait(0.5);
    $page->screenshot(filename: "r5-admin-drawer-{$locale}-{$width}");
    $labels = $page->script(<<<'JS'
        [...document.querySelectorAll('.fi-sidebar .fi-sidebar-item-label, .fi-sidebar .fi-sidebar-group-label')]
            .filter(e => e.getBoundingClientRect().width > 0)
            .map(e => ({ text: e.innerText.trim(), cut: e.scrollWidth > e.clientWidth + 1 || e.getBoundingClientRect().right > document.documentElement.clientWidth + 1 }))
        JS);
    expect(count($labels))->toBeGreaterThan(5, "drawer {$locale} @ {$width}px: no visible labels");
    $truncated = implode(' | ', array_column(array_filter($labels, static fn (array $l): bool => $l['cut']), 'text'));
    if ($truncated !== '') {
        $problems[] = "drawer {$locale} @ {$width}px: truncated labels: {$truncated}";
    }

    $page = phone('/admin/b/polish-house/permits', warm: true);
    $page->resize($width, $height);
    $page->wait(0.4);
    $page->screenshot(filename: "r5-admin-permits-{$locale}-{$width}");
    $page->assertNoJavaScriptErrors();
    $problems = [...$problems, ...adminTopBarProblems($page, "permits {$locale} @ {$width}px")];

    // The table itself does not scroll sideways ("Dzīvoklis" used to sit past the right edge).
    expect((bool) $page->script("!!document.querySelector('.fi-ta-content-ctn') && !!document.querySelector('.fi-ta-header-toolbar')"))->toBeTrue('permit table markup not found');
    $tableOverflow = (int) $page->script("(() => { const c = document.querySelector('.fi-ta-content-ctn'); return c.scrollWidth - c.clientWidth; })()");
    if ($tableOverflow > 1) {
        $problems[] = "permit table {$locale} @ {$width}px scrolls sideways by {$tableOverflow}px";
    }

    // No empty band above the search: the toolbar's actions slot only holds bulk-action buttons that stay hidden until
    // a row is selected, yet it kept a 36 px row + 16 px gap of its own when the search wrapped under it on a phone.
    $toolbar = (int) $page->script("Math.round(document.querySelector('.fi-ta-header-toolbar').getBoundingClientRect().height)");
    if ($toolbar > 72) {
        $problems[] = "permit table {$locale} @ {$width}px: empty band above the search (toolbar {$toolbar}px high)";
    }

    // ...and the slot comes back as soon as a selection makes a bulk action ("Pagarināt līdz…") available.
    expect((bool) $page->script("!!document.querySelector('.fi-ta-record-checkbox')"))->toBeTrue('no record checkbox');
    $page->script("document.querySelector('.fi-ta-record-checkbox').click()");
    waitUntil($page, "(() => { const s = document.querySelector('.fi-ta-header-toolbar > .fi-ta-actions'); return !!s && s.getBoundingClientRect().height > 0 && [...s.querySelectorAll('button')].some(b => b.offsetParent !== null); })()");
    $page->screenshot(filename: "r5-admin-permits-selected-{$locale}-{$width}");
    $page->script("document.querySelector('.fi-ta-record-checkbox').click()");
    $page->script('window.scrollTo(0, 0)');
    $page->script("document.querySelector('.fi-ta-content-ctn').scrollLeft = 10000");
    $page->screenshot(filename: "r5-admin-permits-scrolled-{$locale}-{$width}");

    assertNoHorizontalScroll($page, "admin permits {$locale} @ {$width}px");
    expect($problems)->toBe([]);
})->with('admin locales')->with('phone widths');

it('shows the other staff lists as cards on a phone', function (string $slug): void {
    $this->actingAs($this->admin);
    steppedUp($this->admin, 'totp');

    $page = phone("/admin/b/polish-house/{$slug}", warm: true);
    $page->resize(390, 844);
    $page->wait(0.4);
    $page->screenshot(filename: "r5-admin-{$slug}-390");
    $page->assertNoJavaScriptErrors();
    expect((bool) $page->script("!!document.querySelector('.fi-ta-content-ctn, .fi-ta-empty-state')"))->toBeTrue("{$slug}: no table");
    $overflow = (int) $page->script("(() => { const c = document.querySelector('.fi-ta-content-ctn'); return c ? c.scrollWidth - c.clientWidth : 0; })()");
    expect($overflow)->toBeLessThanOrEqual(1, "{$slug} table scrolls sideways by {$overflow}px");
    assertNoHorizontalScroll($page, "admin {$slug} @ 390px");
})->with(['vehicles', 'sightings', 'parking-officer-tasks']);

dataset('resident screens', [
    'home' => ['/b/polish-house', 'home'],
    'heating' => ['/b/polish-house/heating', 'heating'],
    'parking' => ['/b/polish-house/parking', 'parking'],
    'me' => ['/b/polish-house/me', 'me'],
]);

dataset('review widths', [
    'phone 390' => [390, 844],
    'desktop 1440' => [1440, 900],
]);

it('renders the resident screens cleanly at phone and desktop widths', function (string $path, string $name, int $width, int $height): void {
    $this->actingAs($this->admin);

    $page = phone($path, warm: true);
    $page->resize($width, $height);
    $page->wait(0.4);
    $page->screenshot(filename: "r5-{$name}-{$width}");
    $page->assertNoJavaScriptErrors();
    assertNoHorizontalScroll($page, "{$path} @ {$width}px");

    if ($name === 'heating') {
        // The space under "Apzīmējumi" in a full-page shot is the in-flow slot of the sticky "Ziņot" button: scrolled
        // to the end of the page the button sits exactly there, between the legend and the next card (no dead gap).
        $page->script('window.scrollTo(0, document.documentElement.scrollHeight)');
        $page->wait(0.3);
        $page->screenshot(filename: "r5-{$name}-{$width}-end", fullPage: false);
        $slot = $page->script(<<<'JS'
            (() => {
                const legend = [...document.querySelectorAll('main details.card')].find(d => d.querySelector('.lucide-info, svg'));
                const cta = document.querySelector('.sticky-action');
                if (!legend || !cta) return null;
                const l = legend.getBoundingClientRect(), c = cta.getBoundingClientRect();
                const next = cta.closest('[x-data]')?.nextElementSibling ?? cta.parentElement.nextElementSibling;
                return { gapAbove: Math.round(c.top - l.bottom), gapBelow: next ? Math.round(next.getBoundingClientRect().top - c.bottom) : 0 };
            })()
            JS);
        expect($slot)->not->toBeNull('legend or sticky report button not found')
            ->and($slot['gapAbove'])->toBeLessThanOrEqual(40, "heating @ {$width}px: {$slot['gapAbove']} px empty above the report button")
            ->and($slot['gapBelow'])->toBeLessThanOrEqual(40, "heating @ {$width}px: {$slot['gapBelow']} px empty below the report button");
    }
})->with('resident screens')->with('review widths');

it('keeps the resident top bar on one row for an administrator on a phone', function (string $locale, int $width, int $height): void {
    $this->admin->forceFill(['locale' => $locale])->save();
    $this->actingAs($this->admin);

    $page = phone('/b/polish-house', warm: true);
    $page->resize($width, $height);
    $page->wait(0.3);
    $page->screenshot(filename: "r5-shell-bar-{$locale}-{$width}");
    assertNoHorizontalScroll($page, "resident top bar {$locale} @ {$width}px");

    $bar = $page->script(<<<'JS'
        (() => {
            const bar = document.querySelector('.shell-bar');
            const sw = bar.querySelector('[data-testid="view-switch"] a');
            const pill = bar.querySelector('button[aria-haspopup="dialog"] .truncate');
            return {
                height: Math.round(bar.getBoundingClientRect().height),
                target: sw ? sw.getAttribute('data-view-target') : null,
                name: sw ? sw.textContent.trim() : '',
                pill: pill ? Math.round(pill.getBoundingClientRect().width) : 0,
            };
        })()
        JS);
    // One row is 56–64 px; the old layout put the view switch on a second full-width row (~120 px).
    expect($bar['height'])->toBeLessThanOrEqual(72, "resident top bar {$locale} @ {$width}px is {$bar['height']} px high")
        ->and($bar['target'])->toBe('admin')
        // Below 400 px the switch is just its icon, but it keeps its name for screen readers...
        ->and($bar['name'])->not->toBe('')
        // ...and the house pill keeps room for more than "Test…" (≈ 40 px before; ≈ 75 px at 360, ≈ 105 px at 390 now).
        ->and($bar['pill'])->toBeGreaterThan(64, "house pill text only {$bar['pill']} px wide");
})->with('admin locales')->with('phone widths');

it('renders login and join cleanly at phone and desktop widths', function (string $locale, int $width, int $height): void {
    foreach (['/login' => 'login', '/join' => 'join'] as $path => $name) {
        $page = phone($path, locale: $locale === 'ru' ? 'ru-RU' : 'lv-LV');
        $page->resize($width, $height);
        $page->wait(0.3);
        $page->screenshot(filename: "r5-{$name}-{$locale}-{$width}");
        $page->assertNoJavaScriptErrors();
        assertNoHorizontalScroll($page, "{$path} {$locale} @ {$width}px");
    }
})->with(['lv', 'ru'])->with('review widths');
