<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\HouseEvent;
use App\Models\User;
use App\Policies\Concerns\ResolvesBuildingRoles;

/**
 * House calendar (INFO-006): members and role holders read; building_admin writes any scope, a section_elder only
 * for their own stairwell (e.g. "skaitītāju pārbaude 5. k.t.").
 */
final class HouseEventPolicy
{
    use ResolvesBuildingRoles;

    public function viewAny(User $user): bool
    {
        return $this->isMember($user) || $this->isAdmin($user) || $this->isElder($user);
    }

    public function manage(User $user): bool
    {
        return $this->isAdmin($user) || $this->isElder($user);
    }

    public function create(User $user): bool
    {
        return $this->manage($user);
    }

    public function createFor(User $user, ?int $sectionId): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        return $sectionId !== null && $this->isElderOf($user, $sectionId);
    }

    public function update(User $user, HouseEvent $event): bool
    {
        return $this->createFor($user, $event->section_id);
    }

    public function delete(User $user, HouseEvent $event): bool
    {
        return false;
    }
}
