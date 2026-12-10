<?php

declare(strict_types=1);

namespace App\Policies;

use App\Auth\StepUpService;
use App\Models\ParkingReport;
use App\Models\User;
use App\Policies\Concerns\ChecksParkingGate;

/**
 * ParkingReportPolicy (round 5, PARK-020 / PARK-021):
 * - notifyOwner ("Paziņot auto īpašniekam") / create ("Ziņot par problēmu") — an APPROVED member while resident parking
 *   is live (L2 + module) and the house switched that feature on (settings.parking_features);
 * - the queue (viewAny / view / update / photo / reporters / export) — parking_officer / building_admin at gate L1.
 * Nobody deletes a report by hand (retention does).
 */
final class ParkingReportPolicy
{
    use ChecksParkingGate;

    public function before(User $user, string $ability): ?bool
    {
        return $this->parkingLevel() < 1 || $user->isTombstone() ? false : null;
    }

    public function notifyOwner(User $user): bool
    {
        return $this->residentFeature('owner_notice') && $this->isApprovedMember($user);
    }

    public function create(User $user): bool
    {
        return $this->residentFeature('problem_reports') && $this->isApprovedMember($user);
    }

    public function viewAny(User $user): bool
    {
        return $this->isParkingStaff($user);
    }

    public function view(User $user, ParkingReport $report): bool
    {
        return $this->isParkingStaff($user);
    }

    public function update(User $user, ParkingReport $report): bool
    {
        return $this->isParkingStaff($user);
    }

    public function photo(User $user, ParkingReport $report): bool
    {
        return $this->isParkingStaff($user);
    }

    /**
     * "Ziņotāji": who reported (apartment numbers) — audited with the reporters as data subjects.
     */
    public function reporters(User $user, ParkingReport $report): bool
    {
        return $this->isParkingStaff($user);
    }

    /**
     * "Rādīt numuru": staff with a FRESH step-up (like every reveal); the service adds reason, cap and audit.
     */
    public function reveal(User $user, ParkingReport $report): bool
    {
        return $this->isParkingStaff($user) && app(StepUpService::class)->hasFreshFor($user);
    }

    /**
     * The manager's CSV (no reporter identities; plates only for rows the officer forwarded to the manager).
     */
    public function export(User $user): bool
    {
        return $this->isParkingStaff($user);
    }

    public function delete(User $user, ParkingReport $report): bool
    {
        return false;
    }
}
