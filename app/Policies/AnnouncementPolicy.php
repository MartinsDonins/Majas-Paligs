<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Announcement;
use App\Models\User;
use App\Policies\Concerns\ResolvesBuildingRoles;
use App\Services\Comms\CommsAudience;

/**
 * Announcements and the welcome page (INFO-004 / INFO-002).
 * - viewAny / view: any member (approved or pending — a newcomer sees the history) and every role holder;
 *   a stairwell notice only for that stairwell's people (CommsAudience) — enforced by the queries and here.
 * - manage (Filament list): building_admin or section_elder.
 * - createFor(sectionId): building_admin any scope (null = whole house); elder only their own stairwell.
 * - update / delete: building_admin; elder only notices of their own stairwell (never house-wide, never welcome).
 * - editWelcome: building_admin only.
 */
final class AnnouncementPolicy
{
    use ResolvesBuildingRoles;

    public function viewAny(User $user): bool
    {
        return $this->isMember($user) || $this->isAdmin($user) || $this->isElder($user);
    }

    public function view(User $user, Announcement $announcement): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        if ($announcement->section_id === null || $this->isAdmin($user)) {
            return true;
        }

        $b = $this->building();

        return $b !== null && in_array((int) $announcement->section_id, CommsAudience::sectionIdsFor($user, $b) ?? [], true);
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

    public function update(User $user, Announcement $announcement): bool
    {
        if ($announcement->isWelcome()) {
            return $this->isAdmin($user);
        }

        return $this->createFor($user, $announcement->section_id);
    }

    public function delete(User $user, Announcement $announcement): bool
    {
        return ! $announcement->isWelcome() && $this->update($user, $announcement);
    }

    public function editWelcome(User $user): bool
    {
        return $this->isAdmin($user);
    }
}
