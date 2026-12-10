<?php

declare(strict_types=1);

namespace App\Livewire\House\Concerns;

use App\Models\Apartment;
use App\Models\User;
use App\Tenancy\CurrentBuilding;

/**
 * Shared helpers of the round-5 resident pages: the signed-in user, the apartment of their APPROVED membership in the
 * current building (never a client-supplied id).
 */
trait HouseResident
{
    protected function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    protected function myApartment(): ?Apartment
    {
        $membership = $this->user()->approvedMembershipFor(CurrentBuilding::get());

        return $membership !== null ? Apartment::query()->with('section')->find($membership->apartment_id) : null;
    }

    protected function anyApartment(): ?Apartment
    {
        $membership = $this->user()->membershipFor(CurrentBuilding::get());

        return $membership !== null ? Apartment::query()->with('section')->find($membership->apartment_id) : null;
    }
}
