<?php

declare(strict_types=1);

namespace App\Policies;

use App\Gdpr\CoreGate;
use App\Models\HouseRequest;
use App\Models\User;
use App\Policies\Concerns\ResolvesBuildingRoles;

/**
 * HouseRequestPolicy (MGR-002). Deny by default; tombstones never pass.
 * - viewAny / view: any member (approved or pending) or role holder — the resident payload is structured fields,
 *   the APARTMENT COUNT and the staff note only.
 * - create / support ("Arī mani skar"): approved member, module `requests` on, gate L-core open; support only while open.
 * - viewDetails (reporter's note + photo): the reporter, building_admin, elder of the request's stairwell.
 * - manage (status in progress / resolved / closed, public note): building_admin; elder for their own stairwell.
 * - markReported ("Pieteikts RNP" + ticket number + date) and the manager text: building_admin only.
 * - delete: never (house history; resolved / closed instead).
 */
final class HouseRequestPolicy
{
    use ResolvesBuildingRoles;

    public function viewAny(User $user): bool
    {
        return $this->isMember($user);
    }

    public function view(User $user, HouseRequest $request): bool
    {
        return $this->isMember($user);
    }

    public function create(User $user): bool
    {
        return $this->writable() && $this->isApprovedMember($user);
    }

    public function support(User $user, HouseRequest $request): bool
    {
        return $request->is_open && $this->create($user);
    }

    public function viewDetails(User $user, HouseRequest $request): bool
    {
        if ($user->isTombstone()) {
            return false;
        }

        return ($request->created_by_user_id !== null && (int) $request->created_by_user_id === (int) $user->id)
            || $this->isStaffFor($user, $request);
    }

    public function viewPhoto(User $user, HouseRequest $request): bool
    {
        return $request->hasPhoto() && $this->viewDetails($user, $request);
    }

    /**
     * The manage panel list (building_admin, elders).
     */
    public function manageAny(User $user): bool
    {
        return $this->isAdmin($user) || $this->isElder($user);
    }

    public function manage(User $user, HouseRequest $request): bool
    {
        return $this->isStaffFor($user, $request);
    }

    public function markReported(User $user, ?HouseRequest $request = null): bool
    {
        return $this->isAdmin($user);
    }

    /**
     * Staff may file a request on behalf of the house (e.g. from a phone call); same gate as residents.
     */
    public function createAsStaff(User $user): bool
    {
        return $this->writable() && ($this->isAdmin($user) || $this->isElder($user));
    }

    public function delete(User $user, HouseRequest $request): bool
    {
        return false;
    }

    private function isStaffFor(User $user, HouseRequest $request): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        return $request->section_id !== null && $this->isElderOf($user, (int) $request->section_id);
    }

    private function writable(): bool
    {
        $b = $this->building();

        return $b !== null && $b->settings->moduleEnabled('requests') && CoreGate::status($b)->open;
    }
}
