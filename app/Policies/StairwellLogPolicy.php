<?php

declare(strict_types=1);

namespace App\Policies;

use App\Gdpr\CoreGate;
use App\Models\Apartment;
use App\Models\StairwellLogEntry;
use App\Models\User;
use App\Policies\Concerns\ResolvesBuildingRoles;

/**
 * StairwellLogPolicy (INFO-011). Deny by default; tombstones never pass.
 * - view: building_admin; elder of the entry's stairwell; the reporter; an approved resident whose apartment is in
 *   that stairwell (residents never browse other stairwells' logs).
 * - create: approved member (always in their OWN stairwell — the section comes from the membership, never from input),
 *   module `stairwell_log` on, gate L-core open.
 * - viewDetails (reporter's note + photo): the reporter, building_admin, elder of the stairwell.
 * - viewPhoto: viewDetails, or — for found / lost items whose photo staff approved — anyone who may view the entry.
 * - manage (resolve, public note, approve the photo): building_admin; elder of the stairwell.
 */
final class StairwellLogPolicy
{
    use ResolvesBuildingRoles;

    public function viewAny(User $user): bool
    {
        return $this->isMember($user);
    }

    public function view(User $user, StairwellLogEntry $entry): bool
    {
        if ($user->isTombstone()) {
            return false;
        }

        return $this->isStaffFor($user, $entry)
            || $this->isReporter($user, $entry)
            || $this->residentSectionId($user) === (int) $entry->section_id;
    }

    public function create(User $user): bool
    {
        $b = $this->building();

        return $b !== null && $b->settings->moduleEnabled('stairwell_log') && CoreGate::status($b)->open
            && $this->residentSectionId($user) !== null;
    }

    public function createAsStaff(User $user): bool
    {
        $b = $this->building();

        return $b !== null && $b->settings->moduleEnabled('stairwell_log') && CoreGate::status($b)->open
            && ($this->isAdmin($user) || $this->isElder($user));
    }

    public function viewDetails(User $user, StairwellLogEntry $entry): bool
    {
        return ! $user->isTombstone() && ($this->isReporter($user, $entry) || $this->isStaffFor($user, $entry));
    }

    public function viewPhoto(User $user, StairwellLogEntry $entry): bool
    {
        if (! $entry->hasPhoto()) {
            return false;
        }

        return $this->viewDetails($user, $entry) || ($entry->photo_public && $this->view($user, $entry));
    }

    public function manageAny(User $user): bool
    {
        return $this->isAdmin($user) || $this->isElder($user);
    }

    public function manage(User $user, StairwellLogEntry $entry): bool
    {
        return $this->isStaffFor($user, $entry);
    }

    public function delete(User $user, StairwellLogEntry $entry): bool
    {
        return false;
    }

    /**
     * Stairwell of the user's approved apartment in the current building (null = no approved apartment).
     */
    public function residentSectionId(User $user): ?int
    {
        $b = $this->building();
        if ($b === null || $user->isTombstone()) {
            return null;
        }

        $membership = $user->approvedMembershipFor($b);
        if ($membership === null) {
            return null;
        }

        $section = Apartment::query()->whereKey($membership->apartment_id)->value('section_id');

        return $section !== null ? (int) $section : null;
    }

    private function isReporter(User $user, StairwellLogEntry $entry): bool
    {
        return $entry->created_by_user_id !== null && (int) $entry->created_by_user_id === (int) $user->id;
    }

    private function isStaffFor(User $user, StairwellLogEntry $entry): bool
    {
        return $this->isAdmin($user) || $this->isElderOf($user, (int) $entry->section_id);
    }
}
