<?php

declare(strict_types=1);

use App\Auth\StepUpService;
use App\Enums\BuildingRoleType;
use App\Filament\Manage\Pages\BuildingSettingsPage;
use App\Filament\Manage\Resources\AnnouncementResource\Pages\ListAnnouncements;
use App\Filament\Manage\Resources\HouseEventResource\Pages\ListHouseEvents;
use App\Filament\Manage\Resources\PollResource\Pages\ListPolls;
use App\Models\Announcement;
use App\Models\Building;
use App\Models\HouseEvent;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * Round 5 — the staff write path is the house panel (Filament): create through each resource's action with the real
 * form data (the "house" scope sentinel, the poll repeater), refusals as a notification that keeps the modal open, and
 * the four module switches on the settings page.
 */

beforeEach(function (): void {
    $this->b = commsHouse('panel-comms');
    $this->admin = commsAdmin($this->b);
});

function inPanel(Building $b, User $user): void
{
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('manage'));
    Filament::setTenant($b);
    app(StepUpService::class)->markFresh($user, inBuilding($b, fn () => $user->isBuildingAdmin($b)) ? 'totp' : 'email');
}

it('creates a house-wide announcement and the welcome page through the panel', function (): void {
    inPanel($this->b, $this->admin);

    inBuilding($this->b, fn () => Livewire::actingAs($this->admin)->test(ListAnnouncements::class)
        ->callTableAction('create', data: [
            'category' => 'meeting', 'section' => 'house',
            'title_lv' => 'Kopsapulce 15. decembrī', 'title_ru' => 'Общее собрание 15 декабря',
            'body_lv' => 'Pagalmā plkst. 18:00.', 'body_ru' => 'Во дворе в 18:00.',
            'pinned' => true, 'publish' => true,
        ])
        ->assertHasNoTableActionErrors()
        ->callTableAction('welcome', data: [
            'title_lv' => 'Sveicam mājā', 'title_ru' => 'Добро пожаловать', 'body_lv' => 'Pārvaldnieks: SIA Piemērs', 'body_ru' => 'Управляющий: SIA Piemērs',
        ])
        ->assertHasNoTableActionErrors());

    $a = inBuilding($this->b, fn () => Announcement::query()->where('kind', 'notice')->firstOrFail());
    expect($a->section_id)->toBeNull()->and($a->pinned)->toBeTrue()->and($a->published_at)->not->toBeNull()
        ->and($a->getTranslation('title', 'ru'))->toBe('Общее собрание 15 декабря')
        ->and(inBuilding($this->b, fn () => Announcement::query()->where('kind', 'welcome')->count()))->toBe(1);
});

it('refuses a door code with a notification and stores nothing', function (): void {
    inPanel($this->b, $this->admin);

    inBuilding($this->b, fn () => Livewire::actingAs($this->admin)->test(ListAnnouncements::class)
        ->callTableAction('create', data: [
            'category' => 'general', 'section' => 'house',
            'title_lv' => 'Jauns kods', 'title_ru' => 'Новый код',
            'body_lv' => 'Durvju kods tagad 5821', 'body_ru' => 'Код двери теперь 5821', 'publish' => true,
        ])
        ->assertNotified(__('comms.lint.door_code')));

    expect(inBuilding($this->b, fn () => Announcement::query()->count()))->toBe(0);
});

it('offers an elder only their own stairwell and creates the entry there', function (): void {
    $elder = makeUser();
    grantRole($elder, $this->b, BuildingRoleType::SectionElder, 2);
    inPanel($this->b, $elder);
    $two = section($this->b, 2)->id;

    inBuilding($this->b, fn () => Livewire::actingAs($elder)->test(ListHouseEvents::class)
        ->callTableAction('create', data: [
            'kind' => 'maintenance', 'section' => (string) $two,
            'title_lv' => 'Skaitītāju pārbaude', 'title_ru' => 'Проверка счётчиков',
            'starts_at' => now('Europe/Riga')->addDays(4)->format('Y-m-d').' 10:00:00', 'remind_minutes' => '1440',
        ])
        ->assertHasNoTableActionErrors()
        ->callTableAction('create', data: [
            'kind' => 'water', 'section' => 'house',
            'title_lv' => 'Visai mājai', 'title_ru' => 'Всему дому',
            'starts_at' => now('Europe/Riga')->addDays(4)->format('Y-m-d').' 10:00:00', 'remind_minutes' => '0',
        ]));

    $events = inBuilding($this->b, fn () => HouseEvent::query()->get());
    expect($events)->toHaveCount(1)
        ->and($events->first()->section_id)->toBe($two)
        ->and($events->first()->remind_at)->not->toBeNull();
});

it('creates a poll with options from the repeater and closes it early', function (): void {
    inPanel($this->b, $this->admin);

    $list = inBuilding($this->b, fn () => Livewire::actingAs($this->admin)->test(ListPolls::class)
        ->callTableAction('create', data: [
            'section' => 'house',
            'question_lv' => 'Kad rīkot talku?', 'question_ru' => 'Когда устроить субботник?',
            'options' => [['lv' => 'Sestdien', 'ru' => 'В субботу'], ['lv' => 'Svētdien', 'ru' => 'В воскресенье'], ['lv' => 'Nav svarīgi', 'ru' => 'Не важно']],
            'closes_at' => now('Europe/Riga')->addDays(7)->format('Y-m-d H:i:s'),
        ])
        ->assertHasNoTableActionErrors());

    $poll = inBuilding($this->b, fn () => Poll::query()->firstOrFail());
    expect(inBuilding($this->b, fn () => PollOption::query()->where('poll_id', $poll->id)->orderBy('position')->get()->map(fn ($o) => $o->getTranslation('label', 'lv'))->all()))
        ->toBe(['Sestdien', 'Svētdien', 'Nav svarīgi']);

    inBuilding($this->b, fn () => $list->callTableAction('close', $poll)->assertHasNoTableActionErrors());
    expect(inBuilding($this->b, fn () => Poll::query()->find($poll->id)->closed_at))->not->toBeNull();
});

it('switches the four communication modules on the settings page', function (): void {
    $b = makeBuilding('panel-comms-settings', 1, 2, open: true);
    $admin = commsAdmin($b);
    inPanel($b, $admin);

    inBuilding($b, fn () => Livewire::actingAs($admin)->test(BuildingSettingsPage::class)
        ->assertSee(__('comms.settings.announcements_help'))
        ->set('data.module_announcements', true)
        ->set('data.module_calendar', true)
        ->set('data.module_polls', false)
        ->set('data.module_push', true)
        ->call('save')
        ->assertHasNoErrors());

    $modules = $b->refresh()->settings->modules;
    expect($modules['announcements'])->toBeTrue()->and($modules['calendar'])->toBeTrue()
        ->and($modules['polls'])->toBeFalse()->and($modules['push'])->toBeTrue();
});
