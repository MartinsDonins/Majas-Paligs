<?php

declare(strict_types=1);

namespace App\Policies;

use App\Auth\StepUpService;
use App\Models\GuestPass;
use App\Models\User;
use App\Policies\Concerns\ChecksParkingGate;

/**
 * GuestPassPolicy (round 5, PARK-022): issue / end — owner, tenant or family member (approved) of the issuing apartment
 * while resident parking is live and the house switched guest passes on; the officer list (viewAny / reveal / end) —
 * parking_officer / building_admin at gate L1 (a reveal also needs a fresh step-up, RevealService).
 */
final class GuestPassPolicy
{
    use ChecksParkingGate;

    public function before(User $user, string $ability): ?bool
    {
        return $this->parkingLevel() < 1 || $user->isTombstone() ? false : null;
    }

    /**
     * The resident page itself (any approved member may read the apartment's passes).
     */
    public function useFeature(User $user): bool
    {
        return $this->residentFeature('guest_passes') && $this->isApprovedMember($user);
    }

    public function create(User $user, int $apartmentId): bool
    {
        return $this->residentFeature('guest_passes') && $this->canManageVehiclesOf($user, $apartmentId);
    }

    public function end(User $user, GuestPass $pass): bool
    {
        return $this->isParkingStaff($user)
            || ($this->residentFeature('guest_passes') && $this->canManageVehiclesOf($user, (int) $pass->apartment_id));
    }

    public function viewAny(User $user): bool
    {
        return $this->isParkingStaff($user);
    }

    public function view(User $user, GuestPass $pass): bool
    {
        return $this->isParkingStaff($user) || ($this->residentParking() && $this->approvedIn($user, (int) $pass->apartment_id) !== null);
    }

    /**
     * "Rādīt numuru" of a pass: staff with a FRESH step-up (like every reveal); the service adds reason, cap and audit.
     */
    public function reveal(User $user, GuestPass $pass): bool
    {
        return $this->isParkingStaff($user) && app(StepUpService::class)->hasFreshFor($user);
    }

    public function delete(User $user, GuestPass $pass): bool
    {
        return false;
    }
}
