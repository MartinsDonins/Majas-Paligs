<?php

declare(strict_types=1);

namespace App\Services\House;

use App\Audit\AuditLogger;
use App\Enums\HouseRequestCategory;
use App\Enums\HouseRequestPlace;
use App\Enums\HouseRequestStatus;
use App\Gdpr\CoreGate;
use App\Models\Apartment;
use App\Models\Building;
use App\Models\HouseRequest;
use App\Models\HouseRequestSupport;
use App\Models\Section;
use App\Models\User;
use App\Services\Parking\PhotoRejected;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Requests to the manager (MGR-002 "Pieteikumi pārvaldniekam").
 *
 * - A resident files a request for their OWN stairwell (section from the membership's apartment, never from input):
 *   category, optional place / floor, a private note (reporter + staff only) and an optional photo (EXIF stripped).
 *   Their apartment is the first "Arī mani skar" row. Door-code requests refuse a digit run (DoorCodeGuard).
 * - "Arī mani skar": one row per apartment (UNIQUE + insertOrIgnore); residents see the count only.
 * - building_admin marks "Pieteikts" with the manager's ticket number + date (DB CHECK), sets the status and a public
 *   LV/RU note; an elder manages the requests of their own stairwell (never "Pieteikts").
 * - managerText(): a ready-to-send LV message with categories, places and APARTMENT COUNTS — never names, apartment
 *   numbers, the residents' notes or photos.
 * Quota: 5 new requests per user per day. Every write is audited (ids and codes only).
 */
final class HouseRequestService
{
    public const USER_DAY = 5;

    public function __construct(private readonly HousePhotoStore $photos) {}

    /**
     * @param  array{category: string, place?: ?string, floor?: int|string|null, details?: ?string}  $input
     */
    public function create(User $user, Apartment $apartment, array $input, ?string $photoPath = null): HouseActionResult
    {
        $this->authorize($user, 'create', HouseRequest::class);
        $this->assertOwnApartment($user, $apartment);

        [$category, $place, $floor, $details] = $this->clean($input);

        if (HouseRequest::query()->where('created_by_user_id', $user->id)->where('created_at', '>', now()->subDay())->count() >= self::USER_DAY) {
            return new HouseActionResult(HouseActionResult::LIMIT);
        }

        $jpeg = null;
        $photoDropped = false;
        if ($photoPath !== null) {
            try {
                $jpeg = $this->photos->prepare($photoPath);
            } catch (PhotoRejected $e) {
                return new HouseActionResult(HouseActionResult::PHOTO_REJECTED, photoReason: $e->reason);
            }
            $photoDropped = $jpeg === null;
        }

        $id = strtolower((string) Str::ulid());
        $path = $jpeg !== null ? HousePhotoStore::pathFor('requests', $id) : null;

        DB::transaction(function () use ($id, $user, $apartment, $category, $place, $floor, $details, $path, $jpeg): void {
            $request = HouseRequest::query()->create([
                'id' => $id,
                'section_id' => $apartment->section_id,
                'category' => $category,
                'place' => $place,
                'floor' => $floor,
                'details' => $details,
                'photo_path' => $path,
                'photo_bytes' => $jpeg !== null ? strlen($jpeg) : null,
                'status' => HouseRequestStatus::New,
                'source' => 'resident',
                'created_by_user_id' => $user->id,
                'created_by_apartment_id' => $apartment->id,
            ]);

            $this->insertSupport($request, (int) $apartment->id, (int) $user->id);

            if ($path !== null && $jpeg !== null) {
                HousePhotoStore::put($path, $jpeg);
            }

            AuditLogger::record('house_request.create', $request, data: ['category' => $category->value, 'photo' => $path !== null]);
        });

        return new HouseActionResult(HouseActionResult::CREATED, id: $id, photoDropped: $photoDropped);
    }

    /**
     * A request filed by staff for the house (phone call, own observation): optional stairwell, no apartment row.
     *
     * @param  array{category: string, section_id?: int|string|null, place?: ?string, floor?: int|string|null, details?: ?string}  $input
     */
    public function createAsStaff(User $user, array $input): HouseRequest
    {
        $this->authorize($user, 'createAsStaff', HouseRequest::class);
        [$category, $place, $floor, $details] = $this->clean($input);

        $sectionId = filled($input['section_id'] ?? null) ? (int) Section::query()->findOrFail((int) $input['section_id'])->id : null;
        $building = CurrentBuilding::get();
        if (! $user->isBuildingAdmin($building) && ($sectionId === null || ! in_array($sectionId, $user->elderSectionIds($building), true))) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $category, $place, $floor, $details, $sectionId): HouseRequest {
            $request = HouseRequest::query()->create([
                'section_id' => $sectionId,
                'category' => $category,
                'place' => $place,
                'floor' => $floor,
                'details' => $details,
                'status' => HouseRequestStatus::New,
                'source' => 'staff',
                'created_by_user_id' => $user->id,
            ]);

            AuditLogger::record('house_request.create', $request, data: ['category' => $category->value, 'photo' => false, 'staff' => true]);

            return $request;
        });
    }

    /**
     * "Arī mani skar" for the user's approved apartment. Returns true when a new row was added (idempotent).
     */
    public function support(User $user, HouseRequest $request): bool
    {
        $this->authorize($user, 'support', $request);
        CoreGate::assertOpen(CurrentBuilding::get());

        $membership = $user->approvedMembershipFor(CurrentBuilding::get());
        if ($membership === null) {
            throw new AuthorizationException;
        }

        $added = $this->insertSupport($request, (int) $membership->apartment_id, (int) $user->id);
        if ($added) {
            AuditLogger::record('house_request.support', $request);
        }

        return $added;
    }

    /**
     * "Pieteikts pārvaldniekam" — building_admin with the manager's ticket number and date.
     */
    public function markReported(User $user, HouseRequest $request, string $ref, string $date): void
    {
        $this->authorize($user, 'markReported', $request);
        $ref = trim($ref);
        if ($ref === '' || mb_strlen($ref) > 60) {
            throw ValidationException::withMessages(['manager_ref' => __('house.request.ref_invalid')]);
        }
        try {
            $day = CarbonImmutable::parse($date, 'Europe/Riga')->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['reported_at' => __('house.request.date_invalid')]);
        }
        if ($day->isAfter(now('Europe/Riga')->endOfDay())) {
            throw ValidationException::withMessages(['reported_at' => __('house.request.date_invalid')]);
        }

        $request->forceFill([
            'status' => HouseRequestStatus::Reported,
            'manager_ref' => $ref,
            'reported_at' => $day->toDateString(),
            'resolved_at' => null,
        ])->save();

        AuditLogger::record('house_request.reported', $request, data: ['reported_at' => $day->toDateString()]);
    }

    /**
     * New status (not "reported" — that one needs markReported). Resolving / closing sets resolved_at.
     */
    public function setStatus(User $user, HouseRequest $request, HouseRequestStatus $status): void
    {
        $this->authorize($user, 'manage', $request);
        if ($status === HouseRequestStatus::Reported) {
            throw ValidationException::withMessages(['status' => __('house.request.use_mark_reported')]);
        }

        $request->forceFill([
            'status' => $status,
            'resolved_at' => $status->isOpen() ? null : now(),
        ])->save();

        AuditLogger::record('house_request.status', $request, data: ['status' => $status->value]);
    }

    /**
     * Public note shown to every resident (LV / RU, ≤ 300 characters each).
     */
    public function setPublicNote(User $user, HouseRequest $request, ?string $lv, ?string $ru): void
    {
        $this->authorize($user, 'manage', $request);
        $note = array_filter([
            'lv' => self::short($lv, 300),
            'ru' => self::short($ru, 300),
        ], static fn (?string $v): bool => $v !== null);

        $request->forceFill(['public_note' => $note === [] ? null : $note])->save();

        AuditLogger::record('house_request.note', $request);
    }

    /**
     * Number of distinct apartments that support each request.
     *
     * @param  Collection<int, HouseRequest>  $requests
     * @return array<string, int>
     */
    public static function supportCounts(Collection $requests): array
    {
        if ($requests->isEmpty()) {
            return [];
        }

        return HouseRequestSupport::query()
            ->whereIn('house_request_id', $requests->pluck('id'))
            ->selectRaw('house_request_id, count(DISTINCT apartment_id) AS c')
            ->groupBy('house_request_id')
            ->pluck('c', 'house_request_id')
            ->map(static fn ($c): int => (int) $c)
            ->all();
    }

    public function supportedBy(User $user, HouseRequest $request): bool
    {
        $membership = $user->approvedMembershipFor(CurrentBuilding::get());

        return $membership !== null && HouseRequestSupport::query()
            ->where('house_request_id', $request->id)->where('apartment_id', $membership->apartment_id)->exists();
    }

    /**
     * Ready-to-send LV text for the manager: address, one numbered line per request with category, stairwell, place,
     * floor, the number of apartments affected and the first report date, plus the staff note (LV). No personal data.
     *
     * @param  Collection<int, HouseRequest>  $requests
     */
    public function managerText(Building $building, Collection $requests): string
    {
        $counts = self::supportCounts($requests);
        $sections = Section::query()->whereIn('id', $requests->pluck('section_id')->filter())->pluck('number', 'id');
        $lines = [];

        foreach ($requests->values() as $i => $r) {
            $parts = [$r->category->label('lv')];
            if ($r->section_id !== null && isset($sections[$r->section_id])) {
                $parts[] = __('house.manager_text.stairwell', ['n' => $sections[$r->section_id]], 'lv');
            } else {
                $parts[] = __('house.manager_text.whole_house', [], 'lv');
            }
            if ($r->place !== null) {
                $parts[] = mb_strtolower($r->place->label('lv'));
            }
            if ($r->floor !== null) {
                $parts[] = __('house.manager_text.floor', ['n' => $r->floor], 'lv');
            }

            $count = $counts[$r->id] ?? 0;
            $line = ($i + 1).'. '.implode(', ', $parts).'. ';
            if ($count > 0) {
                $line .= trans_choice('house.manager_text.apartments', $count, ['count' => $count], 'lv').' ';
            }
            $line .= __('house.manager_text.since', ['date' => $r->created_at->setTimezone('Europe/Riga')->format('d.m.Y')], 'lv');
            $note = $r->publicNote('lv');
            if ($note !== null) {
                $line .= ' '.$note;
            }
            $lines[] = $line;
        }

        return implode("\n", array_filter([
            __('house.manager_text.greeting', [], 'lv'),
            '',
            __('house.manager_text.intro', [
                'address' => trim($building->address_line.', '.$building->city, ', '),
                'date' => now('Europe/Riga')->format('d.m.Y'),
            ], 'lv'),
            '',
            ...$lines,
            '',
            __('house.manager_text.ask', [], 'lv'),
            '',
            __('house.manager_text.closing', [], 'lv'),
        ], static fn (?string $l): bool => $l !== null));
    }

    private function insertSupport(HouseRequest $request, int $apartmentId, int $userId): bool
    {
        return HouseRequestSupport::query()->insertOrIgnore([
            'building_id' => CurrentBuilding::id(),
            'house_request_id' => $request->id,
            'apartment_id' => $apartmentId,
            'user_id' => $userId,
            'created_at' => now(),
        ]) > 0;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: HouseRequestCategory, 1: ?HouseRequestPlace, 2: ?int, 3: ?string}
     */
    private function clean(array $input): array
    {
        $category = HouseRequestCategory::tryFrom((string) ($input['category'] ?? ''));
        if ($category === null) {
            throw ValidationException::withMessages(['category' => __('house.request.category_required')]);
        }

        $place = filled($input['place'] ?? null) ? HouseRequestPlace::tryFrom((string) $input['place']) : null;
        if (filled($input['place'] ?? null) && $place === null) {
            throw ValidationException::withMessages(['place' => __('house.request.place_invalid')]);
        }

        $floor = filled($input['floor'] ?? null) ? (int) $input['floor'] : null;
        if ($floor !== null && ($floor < -2 || $floor > 40)) {
            throw ValidationException::withMessages(['floor' => __('house.request.floor_invalid')]);
        }

        $details = self::short(isset($input['details']) ? (string) $input['details'] : null, 500);
        if ($category === HouseRequestCategory::DoorCode && DoorCodeGuard::looksLikeCode($details)) {
            throw ValidationException::withMessages(['details' => __('house.request.no_code')]);
        }

        return [$category, $place, $floor, $details];
    }

    private function assertOwnApartment(User $user, Apartment $apartment): void
    {
        $membership = $user->approvedMembershipFor(CurrentBuilding::get());
        if ($membership === null || (int) $membership->apartment_id !== (int) $apartment->id) {
            throw new AuthorizationException;
        }
    }

    private function authorize(User $user, string $ability, mixed $arguments): void
    {
        Gate::forUser($user)->authorize($ability, $arguments);
    }

    private static function short(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $max) {
            throw ValidationException::withMessages(['details' => __('house.request.too_long', ['max' => $max])]);
        }

        return $value;
    }
}
