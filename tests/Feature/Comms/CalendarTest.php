<?php

declare(strict_types=1);

use App\Enums\BuildingRoleType;
use App\Jobs\SendHousePush;
use App\Models\HouseEvent;
use App\Models\User;
use App\Services\Comms\HouseEventService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/*
 * INFO-006 — the house calendar: planned outages, meetings, BIS deadlines, maintenance visits; reminders by push.
 */

beforeEach(function (): void {
    $this->b = commsHouse('cal-house');
    $this->admin = commsAdmin($this->b);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function commsSaveEvent(object $test, array $overrides = [], ?User $actor = null): HouseEvent
{
    return inBuilding($test->b, fn () => app(HouseEventService::class)->save($actor ?? $test->admin, $overrides + [
        'kind' => 'water',
        'section_id' => null,
        'title_lv' => 'Karstā ūdens atslēgums',
        'title_ru' => 'Отключение горячей воды',
        'starts_at' => now('Europe/Riga')->addDays(2)->setTime(9, 0)->format('Y-m-d H:i:s'),
        'ends_at' => now('Europe/Riga')->addDays(2)->setTime(15, 0)->format('Y-m-d H:i:s'),
        'remind_minutes' => 1440,
    ]));
}

it('shows upcoming entries in the calendar and the next ones on Home', function (): void {
    commsSaveEvent($this);
    commsSaveEvent($this, ['kind' => 'bis_vote', 'title_lv' => 'BIS balsojums par pārvaldnieku', 'title_ru' => 'Голосование в BIS об управляющем', 'link_url' => 'https://bis.gov.lv/', 'remind_minutes' => 0, 'ends_at' => null]);

    $resident = makeUser();
    member($resident, $this->b, 2);

    $this->actingAs($resident)->get('/b/cal-house/calendar')->assertOk()
        ->assertSee('Karstā ūdens atslēgums')->assertSee('BIS balsojums par pārvaldnieku')->assertSee(__('comms.calendar.open_bis'));
    $this->actingAs($resident)->get('/b/cal-house')->assertOk()->assertSee('Karstā ūdens atslēgums')->assertSee('data-testid="home-event"', false);
});

it('hides cancelled entries and entries of another stairwell', function (): void {
    $cancelled = commsSaveEvent($this, ['title_lv' => 'Atcelts darbs', 'title_ru' => 'Отменённые работы']);
    inBuilding($this->b, fn () => app(HouseEventService::class)->cancel($this->admin, $cancelled));
    commsSaveEvent($this, ['section_id' => section($this->b, 2)->id, 'kind' => 'maintenance', 'title_lv' => 'Skaitītāju pārbaude 2. k.t.', 'title_ru' => 'Проверка счётчиков 2-й подъезд']);

    $inOne = makeUser();
    member($inOne, $this->b, 1);
    $this->actingAs($inOne)->get('/b/cal-house/calendar')->assertOk()->assertDontSee('Atcelts darbs')->assertDontSee('Skaitītāju pārbaude 2. k.t.');

    $inTwo = makeUser();
    member($inTwo, $this->b, 20);
    $this->actingAs($inTwo)->get('/b/cal-house/calendar')->assertOk()->assertSee('Skaitītāju pārbaude 2. k.t.');
});

it('lets an elder plan only for their own stairwell and refuses non-https links', function (): void {
    $elder = makeUser();
    grantRole($elder, $this->b, BuildingRoleType::SectionElder, 2);

    expect(commsSaveEvent($this, ['section_id' => section($this->b, 2)->id], $elder)->exists)->toBeTrue()
        ->and(fn () => commsSaveEvent($this, ['section_id' => section($this->b, 1)->id], $elder))->toThrow(AuthorizationException::class)
        ->and(fn () => commsSaveEvent($this, ['link_url' => 'http://bis.gov.lv/']))->toThrow(ValidationException::class)
        ->and(fn () => commsSaveEvent($this, ['remind_minutes' => 17]))->toThrow(ValidationException::class);
});

it('sends a due reminder once (comms:maintain) as a push of the kind\'s category', function (): void {
    useVapid();
    Queue::fake();
    $event = commsSaveEvent($this, ['starts_at' => now('Europe/Riga')->addMinutes(50)->format('Y-m-d H:i:s'), 'ends_at' => null, 'remind_minutes' => 60]);
    // remind_at = 10 minutes ago → the reminder time had already passed at save, so it is NOT sent (no late burst).
    expect($event->reminded_at)->not->toBeNull();

    $due = commsSaveEvent($this, ['starts_at' => now('Europe/Riga')->addHours(3)->format('Y-m-d H:i:s'), 'ends_at' => null, 'remind_minutes' => 60]);
    inBuilding($this->b, fn () => HouseEvent::query()->whereKey($due->id)->update(['remind_at' => now()->subMinute()]));

    $this->artisan('comms:maintain')->assertSuccessful();
    $this->artisan('comms:maintain')->assertSuccessful();

    Queue::assertPushed(SendHousePush::class, 1);
    Queue::assertPushed(SendHousePush::class, fn (SendHousePush $job): bool => $job->category === 'outage' && str_contains($job->path, '/calendar') && $job->buildingId === $this->b->id);
    expect(inBuilding($this->b, fn () => HouseEvent::query()->find($due->id)->reminded_at))->not->toBeNull();
});

it('lists the calendar in the house panel for staff', function (): void {
    steppedUp($this->admin);
    commsSaveEvent($this);
    $this->actingAs($this->admin)->get('/admin/b/cal-house/house-events')->assertOk()->assertSee('Karstā ūdens atslēgums');
});
