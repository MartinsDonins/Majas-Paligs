<?php

declare(strict_types=1);

namespace App\Providers;

use App\Auth\RememberCookieGuard;
use App\Http\Middleware\EnsureBuildingRole;
use App\Http\Middleware\EnsureMember;
use App\Http\Middleware\EnsureModule;
use App\Http\Middleware\EnsurePinChanged;
use App\Http\Middleware\RequireStepUp;
use App\Http\Middleware\SetCurrentBuilding;
use App\Mcp\McpAccess;
use App\Models;
use App\Policies;
use App\Services\Comms\Push\PushSender;
use App\Services\Comms\Push\WebPushSender;
use App\Support\Identifiers;
use App\Support\ProductionGuard;
use App\Tenancy\CurrentBuilding;
use App\Tenancy\CurrentBuildingState;
use Carbon\CarbonImmutable;
use Filament\Resources\Resource;
use Illuminate\Auth\SessionGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Per-unit-of-work tenant context (flushed by queue workers between jobs).
        $this->app->scoped(CurrentBuildingState::class);
        // Per-request MCP bearer authorisation (round 3, ADR 0008): never shared between requests or jobs.
        $this->app->scoped(McpAccess::class);
        // Round 5 — Web Push (UI-006): minishlink/web-push behind an interface (tests bind a fake).
        $this->app->bind(PushSender::class, static fn (): WebPushSender => new WebPushSender);
    }

    public function boot(): void
    {
        Date::use(CarbonImmutable::class);

        // Fail closed on an unauthenticated Redis / downgradable DB TLS — for the long-running services only, so
        // image build steps (package:discover, filament:assets) still run without production secrets.
        if ($this->app->isProduction() && (! $this->app->runningInConsole()
            || $this->app->runningConsoleCommand('horizon', 'schedule:work', 'queue:work', 'migrate'))) {
            ProductionGuard::assert();
        }

        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // The tenant context never outlives a request (the test client re-uses the application instance).
        $this->app->terminating(function (): void {
            CurrentBuilding::endRequest();
            // An MCP bearer authorisation never outlives its request (long-lived workers, the test client).
            $this->app->forgetInstance(McpAccess::class);
        });

        // Admin panel strings live in lang/admin/{lv,ru}.json (same parity check as the resident strings).
        $this->app->make('translator')->addJsonPath(lang_path('admin'));
        // Round 2 roster + CSV import strings (lang/roster/{lv,ru}.json, same parity check).
        $this->app->make('translator')->addJsonPath(lang_path('roster'));
        // First-run strings (FIRSTRUN-001: view switch, platform house page, empty / locked states, "Sākt šeit").
        $this->app->make('translator')->addJsonPath(lang_path('start'));
        // R4 parking + design strings ("Atrodi caurlaidi", guest-permit reports, quick permit entry, analytics).
        $this->app->make('translator')->addJsonPath(lang_path('parking'));
        // Round 5 house communication strings (board, calendar, polls, Web Push; lang/comms/{lv,ru}.json).
        $this->app->make('translator')->addJsonPath(lang_path('comms'));
        // Round 5 house modules: requests to the manager, stairwell log, water losses (lang/house/{lv,ru}.json).
        $this->app->make('translator')->addJsonPath(lang_path('house'));
        // Round 5 neighbour reports + guest passes ("Paziņot auto īpašniekam", problem queue, "Viesa caurlaide").
        $this->app->make('translator')->addJsonPath(lang_path('neighbours'));

        // Filament shows labels exactly as translated: its default English Title Case turned "Kāpņu telpas" into
        // "Kāpņu Telpas" and "Сообщения о тепле" into "Сообщения О Тепле" (QA 2026-10-20).
        Resource::titleCaseModelLabel(false);

        // Explicit binding: full-page Livewire components do not type-hint {building}, so implicit binding
        // would not run. Building is not a tenant model, so this lookup needs no context.
        Route::bind('building', static fn (string $value): Models\Building => Models\Building::query()
            ->where('slug', $value)->firstOrFail());

        $this->registerAuthGuard();
        $this->registerRateLimiters();
        $this->registerLivewire();
        $this->registerPolicies();
    }

    private function registerPolicies(): void
    {
        Gate::policy(Models\Building::class, Policies\BuildingPolicy::class);
        Gate::policy(Models\Apartment::class, Policies\ApartmentPolicy::class);
        Gate::policy(Models\ApartmentMembership::class, Policies\ApartmentMembershipPolicy::class);
        Gate::policy(Models\BuildingRole::class, Policies\BuildingRolePolicy::class);
        Gate::policy(Models\RoleInvitation::class, Policies\RoleInvitationPolicy::class);
        Gate::policy(Models\BuildingDocument::class, Policies\BuildingDocumentPolicy::class);
        Gate::policy(Models\DocumentTemplate::class, Policies\DocumentTemplatePolicy::class);
        Gate::policy(Models\ApartmentInvite::class, Policies\InvitePolicy::class);
        Gate::policy(Models\AuditEntry::class, Policies\AuditEntryPolicy::class);
        Gate::policy(Models\User::class, Policies\UserPolicy::class);

        // Package B — heating & outages (MVP-SPEC B.5).
        Gate::policy(Models\HeatingReport::class, Policies\HeatingReportPolicy::class);
        Gate::policy(Models\SurveyRound::class, Policies\SurveyRoundPolicy::class);
        Gate::policy(Models\Incident::class, Policies\IncidentPolicy::class);
        Gate::policy(Models\ManagerReport::class, Policies\ManagerReportPolicy::class);
        Gate::policy(Models\RiserCheck::class, Policies\RiserCheckPolicy::class);
        Gate::policy(Models\RiserDispute::class, Policies\RiserDisputePolicy::class);

        // Package C — parking (MVP-SPEC C.4). Every policy applies ParkingGate in before().
        Gate::policy(Models\Vehicle::class, Policies\VehiclePolicy::class);
        Gate::policy(Models\Permit::class, Policies\PermitPolicy::class);
        Gate::policy(Models\PlateLookup::class, Policies\PlateLookupPolicy::class);
        Gate::policy(Models\Sighting::class, Policies\SightingPolicy::class);
        Gate::policy(Models\ApartmentParkingDeclaration::class, Policies\DeclarationPolicy::class);
        Gate::policy(Models\ParkingExport::class, Policies\ParkingExportPolicy::class);
        Gate::policy(Models\ParkingLot::class, Policies\ParkingLotPolicy::class);
        Gate::policy(Models\ParkingOfficerTask::class, Policies\ParkingOfficerTaskPolicy::class);
        Gate::define('parking-analytics', [Policies\ParkingAnalyticsPolicy::class, 'view']);
        Gate::define('parking-analytics-apartments', [Policies\ParkingAnalyticsPolicy::class, 'viewPerApartment']);
        Gate::define('parking-import', [Policies\PermitImportPolicy::class, 'import']);
        // Round 5 — owner notices + problem reports (one queue) and digital guest passes (PARK-020…PARK-022).
        Gate::policy(Models\ParkingReport::class, Policies\ParkingReportPolicy::class);
        Gate::policy(Models\GuestPass::class, Policies\GuestPassPolicy::class);

        // Round 2 — resident roster (gate L-R in before()) and the shared CSV import pipeline (ROUND2-SPEC §4–§5).
        Gate::policy(Models\ResidentContact::class, Policies\ResidentContactPolicy::class);
        Gate::policy(Models\ImportRun::class, Policies\ImportRunPolicy::class);

        // Round 5 — house communication (announcements + welcome page, calendar, polls).
        Gate::policy(Models\Announcement::class, Policies\AnnouncementPolicy::class);
        Gate::policy(Models\HouseEvent::class, Policies\HouseEventPolicy::class);
        Gate::policy(Models\Poll::class, Policies\PollPolicy::class);

        foreach ([Models\BuildingSeries::class, Models\SeriesSectionLayout::class, Models\SeriesApartmentType::class,
            Models\SeriesRoom::class, Models\SeriesRiser::class, Models\LegalNotice::class, Models\PrivacyNoticeVersion::class,
            Models\Organization::class] as $platformModel) {
            Gate::policy($platformModel, Policies\SeriesPolicy::class);
        }

        foreach ([Models\Section::class, Models\Riser::class, Models\Room::class, Models\LandParcel::class, Models\RiserLink::class] as $structure) {
            Gate::policy($structure, Policies\StructurePolicy::class);
        }

        // Round 5 — requests to the manager, stairwell log (gate L-core in the model guards), water losses.
        Gate::policy(Models\HouseRequest::class, Policies\HouseRequestPolicy::class);
        Gate::policy(Models\StairwellLogEntry::class, Policies\StairwellLogPolicy::class);
        Gate::policy(Models\WaterLossMonth::class, Policies\WaterLossPolicy::class);

        // Invite letters are not a model ability: InvitePolicy::print via a gate name.
        Gate::define('print-invites', static fn (Models\User $user): bool => Gate::forUser($user)->allows('print', Models\ApartmentInvite::class));
    }

    private function registerAuthGuard(): void
    {
        // Session guard whose remember cookie is `__Host-mp_remember` (PLANNING §4.1, AC 14).
        Auth::extend('mp-session', static function (Application $app, string $name, array $config): SessionGuard {
            $guard = new RememberCookieGuard(
                $name,
                Auth::createUserProvider($config['provider'] ?? null),
                $app['session.store'],
                $app['request'],
            );
            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));
            $guard->setRememberDuration((int) config('auth.remember_minutes', 60 * 24 * 180));

            return $guard;
        });
    }

    private function registerRateLimiters(): void
    {
        $ip = static fn (Request $r): string => Identifiers::ipBucket((string) $r->ip());

        RateLimiter::for('locale', static fn (Request $r) => Limit::perMinute(30)->by('locale:'.$ip($r)));
        RateLimiter::for('login-confirm', static fn (Request $r) => Limit::perMinutes(15, 20)->by('login-confirm:'.$ip($r)));
        RateLimiter::for('login-code', static fn (Request $r) => [
            Limit::perMinutes(15, 10)->by('login-code:'.$ip($r)),
        ]);
        // ADR 0009: HTTP-level guard of the Argon2id endpoint (CPU / memory). The calm cooldown screen comes earlier, from
        // PasswordAuthService's own IP limiter (20 wrong passwords per hour).
        RateLimiter::for('login-password', static fn (Request $r) => Limit::perMinutes(15, 40)->by('login-password:'.$ip($r)));

        // MCP (round 3, docs/MCP.md): per client bucket before authentication, per token after it.
        RateLimiter::for('mcp-ip', static fn (Request $r) => Limit::perMinute((int) config('majas.mcp.per_ip_per_minute', 120))->by('mcp-ip:'.$ip($r)));
        RateLimiter::for('mcp', static fn (Request $r) => Limit::perMinute((int) config('majas.mcp.per_token_per_minute', 60))
            ->by('mcp-token:'.(string) $r->attributes->get('mcp_token_id', $ip($r))));

        // /livewire/update: 120/min per session (MVP-SPEC §0).
        RateLimiter::for('livewire', static fn (Request $r) => Limit::perMinute((int) config('majas.livewire_throttle_per_minute', 120))
            ->by('lw:'.($r->hasSession() ? $r->session()->getId() : $ip($r))));
    }

    private function registerLivewire(): void
    {
        Livewire::setUpdateRoute(static fn (array $handle, string $path) => Route::post($path, $handle)
            ->middleware(['web', 'throttle:livewire']));

        // Re-run tenancy, membership, role and step-up checks on every /livewire/update (PLANNING §4.2).
        Livewire::addPersistentMiddleware([
            SetCurrentBuilding::class,
            EnsureMember::class,
            EnsureModule::class,
            EnsureBuildingRole::class,
            RequireStepUp::class,
            EnsurePinChanged::class,
        ]);
    }
}
