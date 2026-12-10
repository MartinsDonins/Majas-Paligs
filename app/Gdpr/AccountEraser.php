<?php

declare(strict_types=1);

namespace App\Gdpr;

use App\Audit\AuditLogger;
use App\Casts\Bytea;
use App\Enums\BuildingRoleType;
use App\Enums\ExportStatus;
use App\Enums\MembershipStatus;
use App\Models\AnnouncementRead;
use App\Models\ApartmentMembership;
use App\Models\Building;
use App\Models\BuildingRole;
use App\Models\DataExport;
use App\Models\LoginToken;
use App\Models\NotificationPreference;
use App\Models\Passkey;
use App\Models\PollVote;
use App\Models\PushSubscription;
use App\Models\ResidentContact;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\RosterContactsErased;
use App\Services\House\HousePhotoStore;
use App\Services\Parking\ParkingReportService;
use App\Services\Parking\VehicleRemovalService;
use App\Services\Roster\ContactVault;
use App\Tenancy\CurrentBuilding;
use App\Tenancy\UserScopedQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * Self-service account deletion (SEC-002, AC 10). Per building: end memberships, revoke roles, remove own
 * vehicles/declarations (Package C hooks in via VehicleRemovalService) — heating reports and confirmations stay
 * as house data pointing at the tombstone. Then the users row becomes a TOMBSTONE: identifiers and credentials
 * nulled, anonymised_at + deleted_at set. audit_entries are NEVER touched (actors render as "Dzēsts lietotājs").
 */
final class AccountEraser
{
    public function erase(User $user): void
    {
        $userId = (int) $user->id;

        $email = $user->email;

        UserScopedQuery::for($user)->eachBuilding(static function (Building $building) use ($userId, $email): void {
            DB::transaction(static function () use ($userId, $building, $email): void {
                // Round 2 (ROUND2-SPEC §5.5): the house's roster rows about me (linked, or my e-mail by blind index).
                // Query-builder delete: the roster gate guard never blocks an erasure. The admins learn a count only.
                $erased = self::eraseRosterContacts($userId, $email);
                if ($erased > 0) {
                    AuditLogger::record('roster.erase', ['resident_contact', 'erasure'], [$userId], data: ['count' => $erased], actorRole: 'self', actorUserId: $userId);
                    $admins = User::query()->whereIn('id', BuildingRole::query()->current()->where('role', BuildingRoleType::BuildingAdmin->value)->pluck('user_id'))
                        ->whereKeyNot($userId)->whereNotNull('email')->whereNull('anonymised_at')->get();
                    Notification::send($admins, new RosterContactsErased($building->name, $erased));
                }

                foreach (ApartmentMembership::query()->where('user_id', $userId)->active()->get() as $membership) {
                    $membership->forceFill(['status' => MembershipStatus::Ended, 'ended_at' => now()])->save();
                    AuditLogger::record('membership.end', $membership, [$userId], reasonCode: 'account_deleted', actorRole: 'self', actorUserId: $userId);
                }

                BuildingRole::query()->where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => now()]);

                // Round 5: read receipts are deleted (the counts drop by one); a poll answer stays the APARTMENT's
                // answer but no longer points at me.
                AnnouncementRead::query()->where('user_id', $userId)->delete();
                PollVote::query()->where('voted_by_user_id', $userId)->update(['voted_by_user_id' => null]);

                // Package C (C.5): own vehicles through the ONE removal path (bound main permits revoked with
                // status_reason=account_deleted + officer task), then the apartment declarations this user made.
                app(VehicleRemovalService::class)->removeAllDeclaredBy($userId);
                DB::table('apartment_parking_declarations')->where('building_id', $building->id)->where('declared_by_user_id', $userId)->delete();

                // Round 5: my private notes and photos on requests / stairwell-log entries go; the structured rows stay
                // as house history (category, stairwell, counts), pointing at the tombstone like heating reports.
                self::eraseHouseNotes((int) $building->id, $userId);

                // Round 5: the person's "+1"s in the parking report queue, photos they took, the reporter link of rows
                // they opened (the row itself stays as house data about the car, without who reported it) and the
                // digital guest passes they issued (their guests' plates). Query builder: never blocked by the gate.
                self::eraseParkingReports($userId, (int) $building->id);
            });
        });

        DB::transaction(static function () use ($user, $userId): void {
            LoginToken::query()->where('user_id', $userId)->delete();
            // Sign-in factors of a tombstone: nothing may log into it any more (users rows are kept, so no cascade).
            Passkey::query()->where('authenticatable_id', $userId)->delete();
            TrustedDevice::query()->where('user_id', $userId)->delete();
            // Round 5: Web Push subscriptions and preferences (platform account data).
            PushSubscription::query()->where('user_id', $userId)->delete();
            NotificationPreference::query()->where('user_id', $userId)->delete();

            foreach (DataExport::query()->where('user_id', $userId)->get() as $export) {
                if ($export->path !== null) {
                    Storage::disk((string) config('majas.exports.disk', 'local'))->delete($export->path);
                }
                $export->forceFill(['status' => ExportStatus::Expired, 'path' => null])->save();
            }

            $user->forceFill([
                'email' => null,
                'email_verified_at' => null,
                'login_handle' => null,
                'pin_hash' => null,
                'password_hash' => null,
                'password_set_at' => null,
                'password_nudge_dismissed_at' => null,
                'pin_temp_code_hash' => null,
                'pin_temp_code_expires_at' => null,
                'pin_locked_until' => null,
                'pin_must_change' => false,
                'display_name' => null,
                'platform_role' => null,
                'app_authentication_secret' => null,
                'app_authentication_recovery_codes' => null,
                'remember_token' => null,
                // Ends every live session of the erased account (EnsureSessionEpoch).
                'auth_epoch' => (int) $user->auth_epoch + 1,
                'notice_version_accepted' => null,
                'anonymised_at' => now(),
            ])->save();

            AuditLogger::record('account.erased', ['user', $userId], [$userId], platform: true, actorRole: 'self', actorUserId: $userId);

            $user->delete(); // soft delete → deleted_at; hard delete later by prune:users after the last audit reference
        });
    }

    private static function eraseParkingReports(int $userId, int $buildingId): void
    {
        $disk = ParkingReportService::disk();
        foreach (DB::table('parking_reports')->where('building_id', $buildingId)->where('photo_user_id', $userId)->whereNotNull('photo_path')->pluck('photo_path') as $path) {
            $disk->delete((string) $path);
        }
        DB::table('parking_reports')->where('building_id', $buildingId)->where('photo_user_id', $userId)
            ->update(['photo_path' => null, 'photo_bytes' => null, 'photo_user_id' => null, 'photo_deleted_at' => now()]);
        DB::table('parking_reports')->where('building_id', $buildingId)->where('reporter_user_id', $userId)
            ->update(['reporter_user_id' => null, 'note' => null, 'place' => null]);
        DB::table('parking_report_reporters')->where('building_id', $buildingId)->where('user_id', $userId)->delete();
        DB::table('guest_passes')->where('building_id', $buildingId)->where('issued_by', $userId)->delete();
    }

    /**
     * Clear the user's private notes and delete their photos in the round-5 house modules of one building.
     */
    private static function eraseHouseNotes(int $buildingId, int $userId): void
    {
        $disk = HousePhotoStore::disk();
        foreach (['house_requests', 'stairwell_log_entries'] as $table) {
            foreach (DB::table($table)->where('building_id', $buildingId)->where('created_by_user_id', $userId)->whereNotNull('photo_path')->pluck('photo_path') as $path) {
                $disk->delete((string) $path);
            }
        }

        DB::table('house_requests')->where('building_id', $buildingId)->where('created_by_user_id', $userId)
            ->update(['details' => null, 'photo_path' => null, 'photo_bytes' => null, 'photo_deleted_at' => DB::raw('CASE WHEN photo_path IS NULL THEN photo_deleted_at ELSE now() END'), 'updated_at' => now()]);
        DB::table('stairwell_log_entries')->where('building_id', $buildingId)->where('created_by_user_id', $userId)
            ->update(['details' => null, 'photo_path' => null, 'photo_bytes' => null, 'photo_public' => false, 'photo_deleted_at' => DB::raw('CASE WHEN photo_path IS NULL THEN photo_deleted_at ELSE now() END'), 'updated_at' => now()]);
    }

    /**
     * Delete the CURRENT building's roster contacts linked to the user or carrying the user's e-mail.
     */
    private static function eraseRosterContacts(int $userId, ?string $email): int
    {
        $bidx = $email !== null ? app(ContactVault::class)->bidx(CurrentBuilding::id(), 'email', ContactVault::normalizeEmail($email)) : null;

        return ResidentContact::query()
            ->where(fn ($q) => $bidx === null ? $q->where('user_id', $userId)
                : $q->where('user_id', $userId)->orWhere('email_bidx', Bytea::literal($bidx)))
            ->delete();
    }
}
