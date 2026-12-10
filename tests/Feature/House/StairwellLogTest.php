<?php

declare(strict_types=1);

use App\Enums\BuildingRoleType;
use App\Livewire\House\StairwellLog;
use App\Models\AuditEntry;
use App\Models\StairwellLogEntry;
use App\Services\House\HouseActionResult;
use App\Services\House\HousePhotoStore;
use App\Services\House\StairwellLogService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\DbRoles;

/*
 * INFO-011 "Kāpņu telpas žurnāls": residents write into their OWN stairwell and see that stairwell's open entries
 * (kind, floor, time, staff note) — never the reporter, never another stairwell. "Kods uzrakstīts uz sienas" stores no
 * text and no photo (service + DB CHECK). A found / lost item's photo reaches the stairwell only after staff approve it.
 */
beforeEach(function (): void {
    Storage::fake('local');
    $this->b = houseBuilding('log-house');
    $this->reporter = makeUser('log-reporter@example.test');
    member($this->reporter, $this->b, 3);       // stairwell 1
    $this->neighbour = makeUser('log-neighbour@example.test');
    member($this->neighbour, $this->b, 9);      // stairwell 1
    $this->other = makeUser('log-other@example.test');
    member($this->other, $this->b, 20);         // stairwell 2
    $this->admin = makeUser('log-admin@example.test');
    grantRole($this->admin, $this->b, BuildingRoleType::BuildingAdmin);
    $this->elder1 = makeUser('log-elder1@example.test');
    grantRole($this->elder1, $this->b, BuildingRoleType::SectionElder, 1);
    $this->elder2 = makeUser('log-elder2@example.test');
    grantRole($this->elder2, $this->b, BuildingRoleType::SectionElder, 2);
    $this->dir = sys_get_temp_dir().'/mp-log-'.uniqid();
    @mkdir($this->dir);
});

function houseLogEntry(object $test, array $input = [], ?string $photo = null, ?object $user = null): HouseActionResult
{
    return inBuilding($test->b, fn () => app(StairwellLogService::class)->create($user ?? $test->reporter, $input + [
        'kind' => 'damage', 'floor' => 4, 'details' => 'Saplēsts pastkastītes vāks pie ieejas.',
    ], $photo));
}

it('writes into the reporter’s own stairwell and shows it to that stairwell only, without the note', function (): void {
    $id = houseLogEntry($this)->id;
    $entry = inBuilding($this->b, fn () => StairwellLogEntry::query()->findOrFail($id));

    expect($entry->section_id)->toBe(section($this->b, 1)->id)
        ->and(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'stairwell_log.create')->count()))->toBe(1);

    $this->actingAs($this->neighbour)->get('/b/log-house/log')->assertOk()
        ->assertSee('data-testid="log-'.$id.'"', false)
        ->assertSee(__('enum.log_kind.damage'))
        ->assertDontSee('pastkastītes vāks');

    $this->actingAs($this->other)->get('/b/log-house/log')->assertOk()->assertDontSee('data-testid="log-'.$id.'"', false);

    $this->actingAs($this->reporter)->get('/b/log-house/log')->assertOk()->assertSee('pastkastītes vāks')->assertSee(__('house.log.mine_title'));

    $view = fn ($u) => inBuilding($this->b, fn () => $u->can('view', $entry));
    $details = fn ($u) => inBuilding($this->b, fn () => $u->can('viewDetails', $entry));
    expect([$view($this->neighbour), $view($this->other), $view($this->elder2), $view($this->admin)])->toBe([true, false, false, true])
        ->and([$details($this->neighbour), $details($this->elder1), $details($this->elder2), $details($this->reporter)])->toBe([false, true, false, true]);
});

it('never stores text or a photo for "code on the wall" (service + DB CHECK)', function (): void {
    $src = houseJpegWithExif($this->dir.'/code.jpg', 400, 300);
    $id = houseLogEntry($this, ['kind' => 'code_on_wall', 'details' => 'Kods 4589 uz sienas 2. stāvā'], $src)->id;
    $entry = inBuilding($this->b, fn () => StairwellLogEntry::query()->findOrFail($id));

    expect($entry->details)->toBeNull()->and($entry->photo_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([]);

    expect(fn () => inBuilding($this->b, fn () => DB::transaction(fn () => StairwellLogEntry::query()->whereKey($id)->update(['details' => 'kods 4589']))))
        ->toThrow(QueryException::class);

    // The staff note on that entry may not carry the code either.
    expect(fn () => inBuilding($this->b, fn () => app(StairwellLogService::class)->setPublicNote($this->elder1, $entry, 'Kods 45 89 nomainīts', null)))
        ->toThrow(ValidationException::class);
});

it('shows a found item’s photo to the stairwell only after staff approve it', function (): void {
    $id = houseLogEntry($this, ['kind' => 'found', 'details' => 'Atslēgas ar zilu piekariņu'], houseJpegWithExif($this->dir.'/keys.jpg', 800, 600))->id;
    $entry = inBuilding($this->b, fn () => StairwellLogEntry::query()->findOrFail($id));
    $url = inBuilding($this->b, fn () => HousePhotoStore::url('log', $id));

    $this->actingAs($this->neighbour)->get($url)->assertForbidden();
    $this->actingAs($this->reporter)->get($url)->assertOk();

    expect(fn () => inBuilding($this->b, fn () => app(StairwellLogService::class)->setPhotoPublic($this->elder2, $entry, true)))->toThrow(AuthorizationException::class);
    inBuilding($this->b, fn () => app(StairwellLogService::class)->setPhotoPublic($this->elder1, $entry, true));
    inBuilding($this->b, fn () => app(StairwellLogService::class)->setPublicNote($this->elder1, $entry->refresh(), 'Atslēgas pie vecākā', 'Ключи у старшего'));

    $this->actingAs($this->neighbour)->get($url)->assertOk();
    $this->actingAs($this->other)->get($url)->assertForbidden();
    $this->actingAs($this->neighbour)->get('/b/log-house/log')->assertOk()->assertSee('Atslēgas pie vecākā')->assertSee(__('house.photo.alt_item'))
        ->assertDontSee('zilu piekariņu');
    $this->neighbour->forceFill(['locale' => 'ru'])->save();
    $this->actingAs($this->neighbour->refresh())->get('/b/log-house/log')->assertSee('Ключи у старшего');

    // Approval is refused for any other kind (DB CHECK backs it up).
    $damage = inBuilding($this->b, fn () => StairwellLogEntry::query()->findOrFail(houseLogEntry($this, photo: houseJpegWithExif($this->dir.'/d.jpg', 300, 200))->id));
    expect(fn () => inBuilding($this->b, fn () => app(StairwellLogService::class)->setPhotoPublic($this->admin, $damage, true)))->toThrow(ValidationException::class)
        ->and(fn () => inBuilding($this->b, fn () => DB::transaction(fn () => StairwellLogEntry::query()->whereKey($damage->id)->update(['photo_public' => true]))))->toThrow(QueryException::class);
});

it('hides resolved entries from the open list and lets only the stairwell’s staff resolve', function (): void {
    $id = houseLogEntry($this)->id;
    $entry = inBuilding($this->b, fn () => StairwellLogEntry::query()->findOrFail($id));

    expect(fn () => inBuilding($this->b, fn () => app(StairwellLogService::class)->resolve($this->elder2, $entry)))->toThrow(AuthorizationException::class)
        ->and(fn () => inBuilding($this->b, fn () => app(StairwellLogService::class)->resolve($this->neighbour, $entry)))->toThrow(AuthorizationException::class);

    inBuilding($this->b, fn () => app(StairwellLogService::class)->resolve($this->elder1, $entry));

    $this->actingAs($this->neighbour)->get('/b/log-house/log')->assertOk()->assertDontSee('data-testid="log-'.$id.'"', false)->assertSee(__('house.log.empty'));
});

it('creates through the Livewire form, drops the note when the kind is "code on the wall"', function (): void {
    inBuilding($this->b, fn () => Livewire::actingAs($this->neighbour)->test(StairwellLog::class)
        ->call('openForm')
        ->set('details', 'teksts')
        ->set('kind', 'code_on_wall')
        ->assertSet('details', '')
        ->assertSee(__('house.log.code_title'))
        ->set('floor', '2')
        ->call('create')
        ->assertHasNoErrors()
        ->assertSet('state', HouseActionResult::CREATED));

    $entry = inBuilding($this->b, fn () => StairwellLogEntry::query()->sole());
    expect($entry->kind->value)->toBe('code_on_wall')->and($entry->floor)->toBe(2)->and($entry->details)->toBeNull();
});

it('refuses residents without an approved apartment and limits entries to 5 a day', function (): void {
    $staffOnly = makeUser('log-staff-only@example.test');
    grantRole($staffOnly, $this->b, BuildingRoleType::Volunteer, 1);
    expect(fn () => houseLogEntry($this, user: $staffOnly))->toThrow(AuthorizationException::class);

    foreach (range(1, 5) as $i) {
        expect(houseLogEntry($this, ['kind' => 'other', 'details' => null])->status)->toBe(HouseActionResult::CREATED);
    }
    expect(houseLogEntry($this, ['kind' => 'other'])->status)->toBe(HouseActionResult::LIMIT);
});

it('lets staff add an entry only for a stairwell they manage', function (): void {
    $service = app(StairwellLogService::class);

    expect(inBuilding($this->b, fn () => $service->createAsStaff($this->elder1, section($this->b, 1)->id, ['kind' => 'stranger', 'floor' => 9])->status))->toBe(HouseActionResult::CREATED)
        ->and(fn () => inBuilding($this->b, fn () => $service->createAsStaff($this->elder1, section($this->b, 2)->id, ['kind' => 'stranger'])))->toThrow(AuthorizationException::class)
        ->and(inBuilding($this->b, fn () => $service->createAsStaff($this->admin, section($this->b, 2)->id, ['kind' => 'lost'])->status))->toBe(HouseActionResult::CREATED);
});

it('prunes photos 30 days after resolution and entries 12 months after, as majas_retention', function (): void {
    $owner = DbRoles::connect('majas_owner');
    [$buildingId] = retentionBuilding($owner, 'retention-house-log');
    $sectionId = (int) $owner->table('sections')->where('building_id', $buildingId)->value('id');
    $row = fn (?string $resolved, ?string $photo, bool $public = false) => [
        'id' => strtolower((string) Str::ulid()), 'building_id' => $buildingId, 'section_id' => $sectionId, 'kind' => 'found',
        'occurred_at' => now(), 'photo_path' => $photo, 'photo_bytes' => $photo ? 10 : null, 'photo_public' => $public,
        'resolved_at' => $resolved, 'source' => 'resident', 'created_at' => now(), 'updated_at' => now(),
    ];
    $requestId = strtolower((string) Str::ulid());

    try {
        $old = $row(now()->subDays(31)->toIso8601String(), "building/{$buildingId}/house/log/old.jpg", true);
        $fresh = $row(now()->subDays(5)->toIso8601String(), "building/{$buildingId}/house/log/new.jpg");
        $open = $row(null, "building/{$buildingId}/house/log/open.jpg");
        $ancient = $row(now()->subMonths(13)->toIso8601String(), null);
        foreach ([$old, $fresh, $open, $ancient] as $r) {
            $owner->table('stairwell_log_entries')->insert($r);
            if ($r['photo_path']) {
                Storage::disk('local')->put($r['photo_path'], 'jpeg');
            }
        }
        $owner->table('house_requests')->insert([
            'id' => $requestId, 'building_id' => $buildingId, 'section_id' => $sectionId, 'category' => 'lift', 'status' => 'resolved',
            'resolved_at' => now()->subDays(40), 'photo_path' => "building/{$buildingId}/house/requests/r.jpg", 'photo_bytes' => 10,
            'source' => 'resident', 'created_at' => now()->subDays(50), 'updated_at' => now(),
        ]);
        Storage::disk('local')->put("building/{$buildingId}/house/requests/r.jpg", 'jpeg');

        config(['database.connections.pgsql_retention.database' => config('database.connections.pgsql.database')]);
        DB::purge('pgsql_retention');
        $this->artisan('prune:house-photos')->assertSuccessful();

        Storage::disk('local')->assertMissing($old['photo_path']);
        Storage::disk('local')->assertExists($fresh['photo_path']);
        Storage::disk('local')->assertExists($open['photo_path']);
        Storage::disk('local')->assertMissing("building/{$buildingId}/house/requests/r.jpg");

        $prunedOld = $owner->table('stairwell_log_entries')->where('id', $old['id'])->first();
        $request = $owner->table('house_requests')->where('id', $requestId)->first();
        expect($prunedOld->photo_path)->toBeNull()->and($prunedOld->photo_public)->toBeFalse()->and($prunedOld->photo_deleted_at)->not->toBeNull()
            ->and($owner->table('stairwell_log_entries')->where('id', $ancient['id'])->exists())->toBeFalse()
            ->and($request->photo_path)->toBeNull()->and($request->category)->toBe('lift');
    } finally {
        $owner->table('house_requests')->where('building_id', $buildingId)->delete();
        $owner->table('stairwell_log_entries')->where('building_id', $buildingId)->delete();
        cleanupRetentionBuilding($owner, $buildingId);
    }
});
