<?php

declare(strict_types=1);

use App\Enums\BuildingRoleType;
use App\Enums\MembershipStatus;
use App\Livewire\Comms\AnnouncementDetail;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Comms\AnnouncementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * INFO-004 / INFO-002 — the house board and the "Jaunajiem kaimiņiem" page.
 */

beforeEach(function (): void {
    $this->b = commsHouse('board-house');
    $this->admin = commsAdmin($this->b);
});

it('shows a house-wide notice to every member — also a pending newcomer who joined after it was posted', function (): void {
    $a = postAnnouncement($this->b, $this->admin);

    $newcomer = makeUser();
    member($newcomer, $this->b, 7, MembershipStatus::Pending);

    $this->actingAs($newcomer)->get('/b/board-house/info')->assertOk()
        ->assertSee('Ūdens atslēgums otrdien')
        ->assertSee(__('comms.board.new'));
    $this->actingAs($newcomer)->get('/b/board-house/info/'.$a->id)->assertOk()->assertSee('Otrdien no 9 līdz 13');
});

it('keeps a stairwell notice inside that stairwell (other stairwells get 404)', function (): void {
    $sectionTwo = section($this->b, 2)->id;
    $a = postAnnouncement($this->b, $this->admin, ['section_id' => $sectionTwo, 'title_lv' => 'Tikai otrajai kāpņu telpai', 'title_ru' => 'Только для второго подъезда']);

    $inTwo = makeUser();
    member($inTwo, $this->b, 13); // stairwell 2 = apartments 13..24
    $inOne = makeUser();
    member($inOne, $this->b, 1);

    $this->actingAs($inTwo)->get('/b/board-house/info')->assertSee('Tikai otrajai kāpņu telpai');
    $this->actingAs($inOne)->get('/b/board-house/info')->assertDontSee('Tikai otrajai kāpņu telpai');
    $this->actingAs($inOne)->get('/b/board-house/info/'.$a->id)->assertNotFound();
});

it('lets an elder write only for their own stairwell, never house-wide', function (): void {
    $elder = makeUser();
    grantRole($elder, $this->b, BuildingRoleType::SectionElder, 1);

    $own = postAnnouncement($this->b, $elder, ['section_id' => section($this->b, 1)->id]);
    expect($own->section_id)->toBe(section($this->b, 1)->id);

    expect(fn () => postAnnouncement($this->b, $elder, ['section_id' => section($this->b, 2)->id]))->toThrow(AuthorizationException::class)
        ->and(fn () => postAnnouncement($this->b, $elder))->toThrow(AuthorizationException::class);

    $resident = makeUser();
    member($resident, $this->b, 2);
    expect(fn () => postAnnouncement($this->b, $resident, ['section_id' => section($this->b, 1)->id]))->toThrow(AuthorizationException::class);
});

it('refuses door codes and plain-http links in LV and RU texts', function (string $field, string $text): void {
    expect(fn () => postAnnouncement($this->b, $this->admin, [$field => $text]))->toThrow(ValidationException::class);
})->with([
    'LV code' => ['body_lv', 'Jaunais durvju kods: 4721'],
    'RU code' => ['body_ru', 'Новый код домофона 4721'],
    'keypad' => ['body_lv', 'Ievadiet #4721 un zvanu'],
    'words between' => ['body_ru', 'Код двери теперь 5821'],
    'http link' => ['body_lv', 'Sīkāk: http://example.test/info'],
]);

it('does not mistake dates, times and apartment numbers for door codes', function (): void {
    $a = postAnnouncement($this->b, $this->admin, ['body_lv' => 'Sapulce 12.12.2026 plkst. 18:00 pie 1. kāpņu telpas, dzīvoklis 145. Durvis būs atvērtas.']);

    expect($a->exists)->toBeTrue();
});

it('hides drafts, future and expired notices from residents', function (): void {
    $draft = postAnnouncement($this->b, $this->admin, ['publish' => false, 'title_lv' => 'Melnraksts A', 'title_ru' => 'Черновик A']);
    $future = postAnnouncement($this->b, $this->admin, ['published_at' => now('Europe/Riga')->addDay()->format('Y-m-d H:i:s'), 'title_lv' => 'Nākotnē B', 'title_ru' => 'Будущее B']);
    $expired = postAnnouncement($this->b, $this->admin, ['published_at' => now('Europe/Riga')->subDays(3)->format('Y-m-d H:i:s'), 'expires_at' => now('Europe/Riga')->subDay()->format('Y-m-d H:i:s'), 'title_lv' => 'Beidzies C', 'title_ru' => 'Истёк C']);

    $resident = makeUser();
    member($resident, $this->b, 3);

    $this->actingAs($resident)->get('/b/board-house/info')->assertOk()
        ->assertDontSee('Melnraksts A')->assertDontSee('Nākotnē B')->assertDontSee('Beidzies C');
    foreach ([$draft, $future, $expired] as $a) {
        $this->actingAs($resident)->get('/b/board-house/info/'.$a->id)->assertNotFound();
    }
});

it('counts readers once each and shows staff only the number, never who', function (): void {
    $a = postAnnouncement($this->b, $this->admin);
    $readers = collect([1, 2, 3])->map(function (int $n): User {
        $u = makeUser("reader{$n}@example.test");
        member($u, $this->b, $n);

        return $u;
    });

    foreach ($readers as $u) {
        $this->actingAs($u)->get('/b/board-house/info/'.$a->id)->assertOk()->assertDontSee('data-testid="read-count"', false);
    }
    $this->actingAs($readers[0])->get('/b/board-house/info/'.$a->id)->assertOk(); // second visit: still one row

    expect(inBuilding($this->b, fn () => AnnouncementRead::query()->where('announcement_id', $a->id)->count()))->toBe(3);

    $html = inBuilding($this->b, fn () => Livewire::actingAs($this->admin)->test(AnnouncementDetail::class, ['announcement' => $a->id])->html());
    expect($html)->toContain(trans_choice('comms.detail.reads', 3, ['count' => 3]))
        ->not->toContain('reader1@example.test')->not->toContain('reader2@example.test');
});

it('audits writes with ids and codes only — never the text', function (): void {
    $a = postAnnouncement($this->b, $this->admin);
    inBuilding($this->b, fn () => app(AnnouncementService::class)->delete($this->admin, $a));

    $rows = AuditEntry::query()->forBuilding($this->b->id)->whereIn('action', ['announcement.save', 'announcement.delete'])->get();
    expect($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        expect(json_encode($row->data, JSON_UNESCAPED_UNICODE))->not->toContain('Ūdens')->not->toContain('Отключение');
    }
});

it('keeps the welcome page admin-only to edit and visible to every member', function (): void {
    $elder = makeUser();
    grantRole($elder, $this->b, BuildingRoleType::SectionElder, 1);
    expect(fn () => inBuilding($this->b, fn () => app(AnnouncementService::class)->saveWelcome($elder, 'A', 'A', 'B', 'B')))->toThrow(AuthorizationException::class);

    inBuilding($this->b, fn () => app(AnnouncementService::class)->saveWelcome($this->admin, 'Sveiki!', 'Привет!', 'Pārvaldnieks: SIA Piemērs', 'Управляющий: SIA Piemērs'));
    inBuilding($this->b, fn () => app(AnnouncementService::class)->saveWelcome($this->admin, 'Sveiki atkal!', 'Привет снова!', 'Pārvaldnieks: SIA Piemērs', 'Управляющий: SIA Piemērs'));
    expect(inBuilding($this->b, fn () => Announcement::query()->where('kind', 'welcome')->count()))->toBe(1);

    $resident = makeUser();
    member($resident, $this->b, 4);
    $this->actingAs($resident)->get('/b/board-house/info/welcome')->assertOk()->assertSee('Sveiki atkal!')->assertSee('SIA Piemērs');
    $this->actingAs($resident)->withCookie('mp_locale', 'ru')->get('/b/board-house/info/welcome')->assertOk();
});

it('answers 404 with the "why closed" page while the board module is off, and leaves Home as it was', function (): void {
    $b = commsHouse('board-off', ['announcements' => false, 'calendar' => false, 'polls' => false, 'push' => false]);
    $resident = makeUser();
    member($resident, $b, 1);

    $this->actingAs($resident)->get('/b/board-off/info')->assertNotFound()->assertSee('data-testid="module-locked"', false);
    $this->actingAs($resident)->get('/b/board-off')->assertOk()->assertDontSee('data-testid="comms-home"', false)->assertDontSee(__('comms.nav'));
});

it('shows pinned and newest notices on Home and the "Ziņas" navigation item', function (): void {
    postAnnouncement($this->b, $this->admin, ['pinned' => true, 'title_lv' => 'Piesprausts paziņojums', 'title_ru' => 'Закреплённое объявление']);
    $resident = makeUser();
    member($resident, $this->b, 5);

    $this->actingAs($resident)->get('/b/board-house')->assertOk()
        ->assertSee('data-testid="comms-home"', false)
        ->assertSee('Piesprausts paziņojums')
        ->assertSee(__('comms.nav'));
});

it('lets the admin manage the board in the house panel; a plain resident cannot', function (): void {
    steppedUp($this->admin);
    $this->actingAs($this->admin)->get('/admin/b/board-house/announcements')->assertOk()->assertSee(__('comms.admin.new_announcement'));

    $resident = makeUser();
    member($resident, $this->b, 6);
    $this->actingAs($resident)->get('/admin/b/board-house/announcements')->assertStatus(403);
});
