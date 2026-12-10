<?php

declare(strict_types=1);

namespace App\Services\Comms;

use App\Models\Apartment;
use App\Models\ApartmentMembership;
use App\Models\Building;
use App\Models\User;

/**
 * Which stairwells' items a person sees on the board, calendar and polls of the CURRENT building:
 * building_admin → every stairwell (null); everybody else → house-wide items plus the stairwell of their own
 * apartment(s) (approved or pending) plus the stairwells they are section_elder of.
 */
final class CommsAudience
{
    /**
     * @return list<int>|null null = all stairwells
     */
    public static function sectionIdsFor(User $user, Building $building): ?array
    {
        if ($user->isBuildingAdmin($building)) {
            return null;
        }

        $apartmentIds = ApartmentMembership::query()->where('user_id', $user->id)->active()->pluck('apartment_id');
        $own = Apartment::query()->whereIn('id', $apartmentIds)->pluck('section_id')->map(static fn ($id): int => (int) $id)->all();

        return array_values(array_unique([...$own, ...$user->elderSectionIds($building)]));
    }

    /**
     * Stairwells this person may WRITE for: null = any (incl. house-wide, building_admin); otherwise own elder
     * stairwells only (never house-wide).
     *
     * @return list<int>|null
     */
    public static function writableSectionIds(User $user, Building $building): ?array
    {
        return $user->isBuildingAdmin($building) ? null : $user->elderSectionIds($building);
    }
}
