<?php

declare(strict_types=1);

namespace App\Services\House;

use App\Audit\AuditLogger;
use App\Enums\StairwellLogKind;
use App\Models\Section;
use App\Models\StairwellLogEntry;
use App\Models\User;
use App\Policies\StairwellLogPolicy;
use App\Services\Parking\PhotoRejected;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stairwell log (INFO-011 "Kāpņu telpas žurnāls"): code written on the wall, damage, strangers, found / lost items.
 *
 * - Residents write into their OWN stairwell only (section from the membership). `code_on_wall` takes no text and no
 *   photo — the code itself must never be stored (DB CHECK as well); other kinds take a private note.
 * - Staff (building_admin; elder of the stairwell) resolve entries, write the public LV/RU note residents see and, for
 *   found / lost items only, approve the photo for the stairwell ("Fotoattēlā nav cilvēku").
 * Quota: 5 entries per user per day. Every write is audited (ids and codes only).
 */
final class StairwellLogService
{
    public const USER_DAY = 5;

    public function __construct(private readonly HousePhotoStore $photos) {}

    /**
     * @param  array{kind: string, floor?: int|string|null, occurred_at?: ?string, details?: ?string}  $input
     */
    public function create(User $user, array $input, ?string $photoPath = null): HouseActionResult
    {
        Gate::forUser($user)->authorize('create', StairwellLogEntry::class);
        $sectionId = app(StairwellLogPolicy::class)->residentSectionId($user);
        if ($sectionId === null) {
            throw new AuthorizationException;
        }

        return $this->store($user, $sectionId, 'resident', $input, $photoPath);
    }

    /**
     * Staff entry for a stairwell the actor manages (admin: any; elder: own).
     *
     * @param  array{kind: string, floor?: int|string|null, occurred_at?: ?string, details?: ?string}  $input
     */
    public function createAsStaff(User $user, int $sectionId, array $input): HouseActionResult
    {
        Gate::forUser($user)->authorize('createAsStaff', StairwellLogEntry::class);
        $section = Section::query()->findOrFail($sectionId);
        $building = CurrentBuilding::get();
        if (! $user->isBuildingAdmin($building) && ! in_array((int) $section->id, $user->elderSectionIds($building), true)) {
            throw new AuthorizationException;
        }

        return $this->store($user, (int) $section->id, 'staff', $input, null);
    }

    public function resolve(User $user, StairwellLogEntry $entry): void
    {
        Gate::forUser($user)->authorize('manage', $entry);
        $entry->forceFill(['resolved_at' => now(), 'resolved_by_user_id' => $user->id])->save();
        AuditLogger::record('stairwell_log.resolve', $entry);
    }

    public function reopen(User $user, StairwellLogEntry $entry): void
    {
        Gate::forUser($user)->authorize('manage', $entry);
        $entry->forceFill(['resolved_at' => null, 'resolved_by_user_id' => null])->save();
        AuditLogger::record('stairwell_log.reopen', $entry);
    }

    public function setPublicNote(User $user, StairwellLogEntry $entry, ?string $lv, ?string $ru): void
    {
        Gate::forUser($user)->authorize('manage', $entry);
        $note = array_filter(['lv' => self::short($lv, 300, 'note_lv'), 'ru' => self::short($ru, 300, 'note_ru')], static fn (?string $v): bool => $v !== null);
        if ($entry->kind === StairwellLogKind::CodeOnWall && DoorCodeGuard::looksLikeCode(implode(' ', $note))) {
            throw ValidationException::withMessages(['note_lv' => __('house.request.no_code')]);
        }

        $entry->forceFill(['public_note' => $note === [] ? null : $note])->save();
        AuditLogger::record('stairwell_log.note', $entry);
    }

    /**
     * Found / lost items only: staff confirm the photo shows no people and make it visible to the stairwell.
     */
    public function setPhotoPublic(User $user, StairwellLogEntry $entry, bool $public): void
    {
        Gate::forUser($user)->authorize('manage', $entry);
        if ($public && (! $entry->kind->allowsPublicPhoto() || ! $entry->hasPhoto())) {
            throw ValidationException::withMessages(['photo_public' => __('house.log.photo_public_refused')]);
        }

        $entry->forceFill(['photo_public' => $public])->save();
        AuditLogger::record('stairwell_log.photo_public', $entry, data: ['public' => $public]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function store(User $user, int $sectionId, string $source, array $input, ?string $photoPath): HouseActionResult
    {
        $kind = StairwellLogKind::tryFrom((string) ($input['kind'] ?? ''));
        if ($kind === null) {
            throw ValidationException::withMessages(['kind' => __('house.log.kind_required')]);
        }

        $floor = filled($input['floor'] ?? null) ? (int) $input['floor'] : null;
        if ($floor !== null && ($floor < -2 || $floor > 40)) {
            throw ValidationException::withMessages(['floor' => __('house.request.floor_invalid')]);
        }

        $details = $kind->allowsText() ? self::short(isset($input['details']) ? (string) $input['details'] : null, 500, 'details') : null;
        if ($kind === StairwellLogKind::CodeOnWall) {
            $photoPath = null;
        }

        $occurred = $this->occurredAt($input['occurred_at'] ?? null);

        if (StairwellLogEntry::query()->where('created_by_user_id', $user->id)->where('created_at', '>', now()->subDay())->count() >= self::USER_DAY) {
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
        $path = $jpeg !== null ? HousePhotoStore::pathFor('log', $id) : null;

        DB::transaction(function () use ($id, $user, $sectionId, $source, $kind, $floor, $occurred, $details, $path, $jpeg): void {
            $entry = StairwellLogEntry::query()->create([
                'id' => $id,
                'section_id' => $sectionId,
                'kind' => $kind,
                'floor' => $floor,
                'occurred_at' => $occurred,
                'details' => $details,
                'photo_path' => $path,
                'photo_bytes' => $jpeg !== null ? strlen($jpeg) : null,
                'source' => $source,
                'created_by_user_id' => $user->id,
            ]);

            if ($path !== null && $jpeg !== null) {
                HousePhotoStore::put($path, $jpeg);
            }

            AuditLogger::record('stairwell_log.create', $entry, data: ['kind' => $kind->value, 'photo' => $path !== null]);
        });

        return new HouseActionResult(HouseActionResult::CREATED, id: $id, photoDropped: $photoDropped);
    }

    /**
     * "Kad?" — within the last 30 days and not in the future (else now).
     */
    private function occurredAt(mixed $value): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        if (! is_string($value) || $value === '') {
            return $now;
        }

        try {
            $at = CarbonImmutable::parse($value, 'Europe/Riga')->utc();
        } catch (\Throwable) {
            return $now;
        }

        return $at->greaterThan($now->addMinutes(5)) || $at->lessThan($now->subDays(30)) ? $now : $at;
    }

    private static function short(?string $value, int $max, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $max) {
            throw ValidationException::withMessages([$field => __('house.request.too_long', ['max' => $max])]);
        }

        return $value;
    }
}
