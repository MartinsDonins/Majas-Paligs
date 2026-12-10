<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\WaterLossMonth;
use App\Policies\Concerns\ResolvesBuildingRoles;

/**
 * WaterLossPolicy (WATER-001): house aggregates from the manager's bill. Members read the trend; only the
 * building_admin enters, corrects or removes a month.
 */
final class WaterLossPolicy
{
    use ResolvesBuildingRoles;

    public function viewAny(User $user): bool
    {
        return $this->isMember($user);
    }

    public function view(User $user, WaterLossMonth $month): bool
    {
        return $this->isMember($user);
    }

    public function create(User $user): bool
    {
        return $this->isAdmin($user);
    }

    public function update(User $user, WaterLossMonth $month): bool
    {
        return $this->isAdmin($user);
    }

    public function delete(User $user, WaterLossMonth $month): bool
    {
        return $this->isAdmin($user);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
