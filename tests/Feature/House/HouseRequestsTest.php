<?php

declare(strict_types=1);

use App\Enums\BuildingRoleType;
use App\Enums\HouseRequestStatus;
use App\Enums\MembershipStatus;
use App\Gdpr\AccountEraser;
use App\Gdpr\CoreGateClosed;
use App\Gdpr\GdprExporter;
use App\Livewire\House\RequestDetail;
use App\Livewire\House\Requests;
use App\Models\AuditEntry;
use App\Models\BuildingPrivacyNotice;
use App\Models\HouseRequest;
use App\Models\HouseRequestSupport;
use App\Services\House\HouseActionResult;
use App\Services\House\HousePhotoStore;
use App\Services\House\HouseRequestService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * MGR-002 "Pieteikumi pārvaldniekam": a resident files a request for their OWN stairwell, neighbours press
 * "Arī mani skar" (one per apartment), residents see apartment COUNTS only — never who, never the reporter's note or
 * photo; building_admin marks "Pieteikts" with the manager's number + date and gets a ready-to-send LV text without
 * personal data. Writes need module `requests` + gate L-core.
 */
beforeEach(function (): void {
    Storage::fake('local');
    $this->b = houseBuilding('req-house');
    $this->reporter = makeUser('req-reporter@example.test');
    member($this->reporter, $this->b, 2);          // stairwell 1
    $this->neighbour = makeUser('req-neighbour@example.test');
    member($this->neighbour, $this->b, 5);         // stairwell 1
    $this->flatmate = makeUser('req-flatmate@example.test');
    member($this->flatmate, $this->b, 2);          // same apartment as the reporter
    $this->other = makeUser('req-other@example.test');
    member($this->other, $this->b, 14);            // stairwell 2
    $this->admin = makeUser('req-admin@example.test');
    grantRole($this->admin, $this->b, BuildingRoleType::BuildingAdmin);
    $this->elder1 = makeUser('req-elder1@example.test');
    grantRole($this->elder1, $this->b, BuildingRoleType::SectionElder, 1);
    $this->elder2 = makeUser('req-elder2@example.test');
    grantRole($this->elder2, $this->b, BuildingRoleType::SectionElder, 2);
    $this->dir = sys_get_temp_dir().'/mp-house-'.uniqid();
    @mkdir($this->dir);
});

function houseCreateRequest(object $test, array $input = [], ?string $photo = null, ?object $user = null, int $apartment = 2): HouseActionResult
{
    $user ??= $test->reporter;

    return inBuilding($test->b, fn () => app(HouseRequestService::class)->create($user, apartment($test->b, $apartment), $input + [
        'category' => 'lift', 'place' => 'lift', 'floor' => 3, 'details' => 'Lifts apstājas starp stāviem, durvis neatveras.',
    ], $photo));
}

it('files a request for the reporter’s own stairwell, counts the reporter’s apartment and audits it', function (): void {
    $result = houseCreateRequest($this);

    expect($result->status)->toBe(HouseActionResult::CREATED);
    $request = inBuilding($this->b, fn () => HouseRequest::query()->findOrFail($result->id));
    $supports = inBuilding($this->b, fn () => HouseRequestSupport::query()->where('house_request_id', $request->id)->get());

    expect($request->section_id)->toBe(section($this->b, 1)->id)
        ->and($request->status)->toBe(HouseRequestStatus::New)
        ->and($request->created_by_apartment_id)->toBe(apartment($this->b, 2)->id)
        ->and($supports)->toHaveCount(1)
        ->and(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'house_request.create')->count()))->toBe(1);
});

it('refuses another apartment than the user’s own (no client-chosen apartment)', function (): void {
    houseCreateRequest($this, apartment: 14);
})->throws(AuthorizationException::class);

it('counts "Arī mani skar" once per apartment, idempotently', function (): void {
    $id = houseCreateRequest($this)->id;
    $request = inBuilding($this->b, fn () => HouseRequest::query()->findOrFail($id));
    $service = app(HouseRequestService::class);

    $added = inBuilding($this->b, fn () => [
        $service->support($this->flatmate, $request),   // same apartment as the reporter
        $service->support($this->neighbour, $request),
        $service->support($this->neighbour, $request),  // twice
        $service->support($this->other, $request),      // another stairwell may confirm a house problem too
    ]);

    expect($added)->toBe([false, true, false, true])
        ->and(inBuilding($this->b, fn () => HouseRequestService::supportCounts(collect([$request]))[$id]))->toBe(3)
        ->and(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'house_request.support')->count()))->toBe(2);
});

it('lets the neighbour support from the list but shows only the count, never the reporter or the note', function (): void {
    $id = houseCreateRequest($this)->id;

    inBuilding($this->b, fn () => Livewire::actingAs($this->neighbour)->test(Requests::class)
        ->assertSee(__('house.request.support'))
        ->call('support', $id)
        ->assertSee(__('house.request.supported'))
        ->assertSee('Skar 2 dzīvokļus.')
        ->assertDontSee('Lifts apstājas')
        ->assertDontSee('req-reporter'));

    $this->actingAs($this->neighbour)->get('/b/req-house/requests/'.$id)->assertOk()
        ->assertSee(__('enum.house_category.lift'))
        ->assertDontSee('Lifts apstājas')
        ->assertDontSee('data-testid="private-details"', false);

    $this->actingAs($this->reporter)->get('/b/req-house/requests/'.$id)->assertOk()
        ->assertSee('Lifts apstājas')
        ->assertSee(__('house.request.private_title'));
});

it('shows the private note to the stairwell’s elder and admin only (policy)', function (): void {
    $id = houseCreateRequest($this)->id;
    $request = inBuilding($this->b, fn () => HouseRequest::query()->findOrFail($id));

    $can = fn ($user) => inBuilding($this->b, fn () => $user->can('viewDetails', $request));

    expect($can($this->reporter))->toBeTrue()
        ->and($can($this->admin))->toBeTrue()
        ->and($can($this->elder1))->toBeTrue()
        ->and($can($this->elder2))->toBeFalse()
        ->and($can($this->neighbour))->toBeFalse()
        ->and($can($this->flatmate))->toBeFalse();
});

it('refuses a digit run in a door-code request (never store a door code)', function (): void {
    expect(fn () => houseCreateRequest($this, ['category' => 'door_code', 'details' => 'Kods 1 4 5 7 vairs nestrādā']))->toThrow(ValidationException::class);
    expect(fn () => houseCreateRequest($this, ['category' => 'door_code', 'details' => 'kods-145-7']))->toThrow(ValidationException::class);

    expect(houseCreateRequest($this, ['category' => 'door_code', 'details' => 'Kods uzrakstīts uz sienas pie ieejas'])->status)->toBe(HouseActionResult::CREATED);
});

it('needs gate L-core and the module for every write', function (): void {
    $id = houseCreateRequest($this)->id;
    $request = inBuilding($this->b, fn () => HouseRequest::query()->findOrFail($id));

    // Gate L-core lost (notice withdrawn): no new request, no "Arī mani skar", and the model guard holds too.
    inBuilding($this->b, fn () => BuildingPrivacyNotice::query()->update(['withdrawn_at' => now()]));
    expect(inBuilding($this->b, fn () => $this->neighbour->can('support', $request)))->toBeFalse()
        ->and(fn () => houseCreateRequest($this))->toThrow(AuthorizationException::class)
        ->and(fn () => inBuilding($this->b, fn () => HouseRequest::query()->create(['category' => 'lift', 'section_id' => section($this->b, 1)->id])))
        ->toThrow(CoreGateClosed::class);
});

it('answers 404 with the "closed module" page while the module is off', function (): void {
    $this->b->forceFill(['settings' => $this->b->settings->with(['modules' => ['requests' => false]])])->save();

    $this->actingAs($this->reporter)->get('/b/req-house/requests')->assertNotFound()->assertSee('data-testid="module-locked"', false);
    expect(fn () => houseCreateRequest($this))->toThrow(AuthorizationException::class);
});

it('keeps pending members read-only', function (): void {
    $pending = makeUser('req-pending@example.test');
    member($pending, $this->b, 7, MembershipStatus::Pending);
    houseCreateRequest($this);

    $this->actingAs($pending)->get('/b/req-house/requests')->assertOk()
        ->assertSee(__('house.pending_read_only'))
        ->assertDontSee('data-testid="request-new"', false);
});

it('limits a user to 5 new requests a day', function (): void {
    foreach (range(1, 5) as $i) {
        expect(houseCreateRequest($this, ['category' => 'cleaning', 'details' => null])->status)->toBe(HouseActionResult::CREATED);
    }

    expect(houseCreateRequest($this, ['category' => 'cleaning'])->status)->toBe(HouseActionResult::LIMIT);
});

it('lets only building_admin mark "Pieteikts" with the manager’s number and date; residents then see it', function (): void {
    $id = houseCreateRequest($this)->id;
    $request = inBuilding($this->b, fn () => HouseRequest::query()->findOrFail($id));
    $service = app(HouseRequestService::class);

    expect(fn () => inBuilding($this->b, fn () => $service->markReported($this->elder1, $request, 'RNP-77', now()->toDateString())))->toThrow(AuthorizationException::class)
        ->and(fn () => inBuilding($this->b, fn () => $service->setStatus($this->admin, $request, HouseRequestStatus::Reported)))->toThrow(ValidationException::class)
        ->and(fn () => inBuilding($this->b, fn () => $service->markReported($this->admin, $request, ' ', now()->toDateString())))->toThrow(ValidationException::class)
        ->and(fn () => inBuilding($this->b, fn () => $service->markReported($this->admin, $request, 'RNP-77', now()->addDays(3)->toDateString())))->toThrow(ValidationException::class);

    inBuilding($this->b, fn () => $service->markReported($this->admin, $request, 'RNP-77', '2026-12-05'));
    $request->refresh();

    expect($request->status)->toBe(HouseRequestStatus::Reported)
        ->and($request->manager_ref)->toBe('RNP-77')
        ->and($request->reported_at->toDateString())->toBe('2026-12-05');

    $this->actingAs($this->other)->get('/b/req-house/requests')->assertOk()->assertSee('Nr. RNP-77')->assertSee('05.12.2026');

    // The elder of the stairwell moves it on; the elder of another stairwell may not.
    inBuilding($this->b, fn () => $service->setStatus($this->elder1, $request, HouseRequestStatus::Resolved));
    expect($request->refresh()->status)->toBe(HouseRequestStatus::Resolved)->and($request->resolved_at)->not->toBeNull()
        ->and(fn () => inBuilding($this->b, fn () => $service->setStatus($this->elder2, $request, HouseRequestStatus::InProgress)))->toThrow(AuthorizationException::class);
});

it('rejects a "reported" row without number and date in the database itself', function (): void {
    $id = houseCreateRequest($this)->id;

    expect(fn () => inBuilding($this->b, fn () => HouseRequest::query()->whereKey($id)->update(['status' => 'reported'])))
        ->toThrow(QueryException::class);
});

it('builds a ready-to-send LV text for the manager with counts and without personal data', function (): void {
    $lift = houseCreateRequest($this)->id;
    houseCreateRequest($this, ['category' => 'lighting', 'place' => 'stairs', 'floor' => 7, 'details' => 'Pie 7. dzīvokļa nedeg lampa'], user: $this->other, apartment: 14);
    $service = app(HouseRequestService::class);
    inBuilding($this->b, fn () => $service->support($this->neighbour, HouseRequest::query()->findOrFail($lift)));
    inBuilding($this->b, fn () => $service->setPublicNote($this->admin, HouseRequest::query()->findOrFail($lift), 'Lifts stāv 3. stāvā', 'Лифт стоит'));

    $text = inBuilding($this->b, fn () => $service->managerText($this->b, HouseRequest::query()->orderBy('created_at')->get()));

    expect($text)->toContain('Labdien!')
        ->toContain($this->b->address_line)
        ->toContain('1. Lifts, 1. kāpņu telpa, lifts, 3. stāvs. Skar 2 dzīvokļus.')
        ->toContain('Lifts stāv 3. stāvā')
        ->toContain('2. Apgaismojums, 2. kāpņu telpa')
        ->toContain('Skar 1 dzīvokli.')
        ->not->toContain('Lifts apstājas')          // reporter's private note
        ->not->toContain('nedeg lampa')
        ->not->toContain('@example.test')
        ->not->toContain('Dz. ');
});

it('re-encodes the photo without EXIF, stores it privately and serves it to the reporter and staff only', function (): void {
    $src = houseJpegWithExif($this->dir.'/in.jpg', 2400, 1800);
    $id = houseCreateRequest($this, photo: $src)->id;
    $request = inBuilding($this->b, fn () => HouseRequest::query()->findOrFail($id));

    expect($request->photo_path)->toBe("building/{$this->b->id}/house/requests/{$id}.jpg");
    $stored = Storage::disk('local')->get($request->photo_path);
    $info = getimagesizefromstring($stored);
    expect($info['mime'])->toBe('image/jpeg')
        ->and(max($info[0], $info[1]))->toBeLessThanOrEqual(1600)
        ->and($stored)->not->toContain('Exif')->not->toContain('GPSLatitude');

    $url = inBuilding($this->b, fn () => HousePhotoStore::url('requests', $id));
    $this->actingAs($this->reporter)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('Cache-Control', 'no-store, private');
    $this->actingAs($this->neighbour)->get($url)->assertForbidden();
    $this->actingAs($this->elder2)->get($url)->assertForbidden();
    $this->actingAs($this->reporter)->get('/b/req-house/files/house-photos/requests/'.$id)->assertForbidden(); // unsigned

    // Staff viewing someone else's photo is audited and visible to the reporter (subject).
    $this->actingAs($this->elder1)->get($url)->assertOk();
    $audit = inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'house_photo.view')->sole());
    expect($audit->subject_user_ids)->toContain($this->reporter->id);
});

it('accepts a client-converted photo through the Livewire form', function (): void {
    $jpeg = UploadedFile::fake()->createWithContent('photo.jpg', (string) file_get_contents(houseJpegWithExif($this->dir.'/ok.jpg', 600, 400)));

    inBuilding($this->b, fn () => Livewire::actingAs($this->reporter)->test(Requests::class)
        ->call('openForm')
        ->set('category', 'lighting')
        ->set('place', 'stairs')
        ->set('details', 'Nedeg gaisma')
        ->set('photo', $jpeg)
        ->call('create')
        ->assertHasNoErrors()
        ->assertSet('state', HouseActionResult::CREATED)
        ->assertSee(__('house.request.thanks')));

    expect(inBuilding($this->b, fn () => HouseRequest::query()->whereNotNull('photo_path')->count()))->toBe(1);
});

it('suggests the open request of the same category before filing a duplicate', function (): void {
    houseCreateRequest($this);

    inBuilding($this->b, fn () => Livewire::actingAs($this->neighbour)->test(Requests::class)
        ->call('openForm')
        ->set('category', 'lift')
        ->assertSee(__('house.request.similar_title'))
        ->set('category', 'cleaning')
        ->assertDontSee(__('house.request.similar_title')));
});

it('re-authorises the support action (a closed request cannot be supported)', function (): void {
    $id = houseCreateRequest($this)->id;
    inBuilding($this->b, fn () => app(HouseRequestService::class)->setStatus($this->admin, HouseRequest::query()->findOrFail($id), HouseRequestStatus::Closed));

    inBuilding($this->b, fn () => Livewire::actingAs($this->neighbour)->test(RequestDetail::class, ['houseRequest' => $id])
        ->call('support', $id)
        ->assertForbidden());
});

it('exports the user’s own requests and marks, and erases the private note on account deletion', function (): void {
    $id = houseCreateRequest($this)->id;
    inBuilding($this->b, fn () => app(HouseRequestService::class)->support($this->neighbour, HouseRequest::query()->findOrFail($id)));

    $mine = (new GdprExporter('x'))->collect($this->reporter)['buildings'][0];
    $theirs = (new GdprExporter('x'))->collect($this->neighbour)['buildings'][0];

    expect($mine['house_requests'][0])->toMatchArray(['category' => 'lift', 'my_note' => 'Lifts apstājas starp stāviem, durvis neatveras.'])
        ->and($theirs['house_requests'])->toBe([])
        ->and($theirs['house_request_supports'][0]['category'])->toBe('lift');

    app(AccountEraser::class)->erase($this->reporter->refresh());
    $request = inBuilding($this->b, fn () => HouseRequest::query()->findOrFail($id));

    expect($request->details)->toBeNull()->and($request->category->value)->toBe('lift');
});
