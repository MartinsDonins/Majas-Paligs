<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\MembershipRole;
use App\Gdpr\CoreGate;
use App\Models\Apartment;
use App\Models\Poll;
use App\Models\User;
use App\Policies\Concerns\ResolvesBuildingRoles;

/**
 * Non-binding polls (INFO-010).
 * - viewAny: members and role holders; results are counts only.
 * - createFor(sectionId): building_admin any scope; elder only their own stairwell.
 * - update (edit before the first vote) / close: the same rule on the poll's scope.
 * - vote: an APPROVED owner / tenant / family member whose apartment is in the poll's scope, poll open, gate L-core
 *   open and the polls module on. One vote per apartment — another member of the same apartment changes it.
 */
final class PollPolicy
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

    public function update(User $user, Poll $poll): bool
    {
        return $this->createFor($user, $poll->section_id);
    }

    public function close(User $user, Poll $poll): bool
    {
        return ! $poll->isClosed() && $this->update($user, $poll);
    }

    public function delete(User $user, Poll $poll): bool
    {
        return false;
    }

    public function vote(User $user, Poll $poll): bool
    {
        return $this->votingApartment($user, $poll) !== null;
    }

    /**
     * The apartment this person votes for, or null when they may not vote.
     */
    public function votingApartment(User $user, Poll $poll): ?Apartment
    {
        $b = $this->building();
        if ($b === null || $user->isTombstone() || ! $poll->isOpen() || ! $b->settings->moduleEnabled('polls') || ! CoreGate::status($b)->open) {
            return null;
        }

        $membership = $user->approvedMembershipFor($b);
        if ($membership === null || ! in_array($membership->role, [MembershipRole::Owner, MembershipRole::Tenant, MembershipRole::Family], true)) {
            return null;
        }

        $apartment = Apartment::query()->find($membership->apartment_id);
        if ($apartment === null || ($poll->section_id !== null && (int) $apartment->section_id !== (int) $poll->section_id)) {
            return null;
        }

        return $apartment;
    }
}
