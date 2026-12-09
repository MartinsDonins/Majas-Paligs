<?php

declare(strict_types=1);

namespace App\Filament\Manage\Pages;

use App\Enums\RevealReason;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Parking\GuestPermitAnalytics;
use App\Services\Parking\ParkingActionFailed;
use App\Services\Parking\RevealService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * "Viesu caurlaižu analītika" (R4, owner request 2026-12-09): which cars park with guest permits how often (distinct
 * days in the last 30 / 90 days, sorted, flag "bieži ar viesa caurlaidi" over config majas.parking.guest_frequent) and
 * which cars use each guest permit. Officer, import and resident reports (permit_plate_observations) — counts over
 * blind indexes, cars as refs ("G-3F9A2C"). The plate only through "Rādīt numuru" = RevealService (fresh step-up,
 * reason, shared cap 10/day, audit, data-subject notice). parking_officer / building_admin at gate L1.
 */
final class GuestPermitAnalyticsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 55;

    protected static ?string $slug = 'parking-guests';

    protected string $view = 'filament.manage.pages.guest-permit-analytics';

    public static function getNavigationGroup(): string
    {
        return __('admin.nav.parking');
    }

    public static function getNavigationLabel(): string
    {
        return __('parking.guests.nav');
    }

    public function getTitle(): string
    {
        return __('parking.guests.title');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('parking-analytics');
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    /**
     * @return list<array{ref: string, days_30: int, days_90: int, permits: int, observations: int, residents: int, last_seen: string, registered: bool, frequent: bool}>
     */
    public function cars(): array
    {
        return app(GuestPermitAnalytics::class)->byPlate();
    }

    /**
     * @return list<array{permit_id: int, number: string, status: string, cars: list<string>, days: int, last_seen: string}>
     */
    public function permits(): array
    {
        return app(GuestPermitAnalytics::class)->byPermit();
    }

    public function frequentDays(): int
    {
        return GuestPermitAnalytics::frequentDays();
    }

    public function revealAction(): Action
    {
        return Action::make('reveal')
            ->label(__('parking.guests.reveal'))
            ->icon(Heroicon::OutlinedEye)
            ->color('warning')
            ->size('sm')
            ->modalHeading(fn (array $arguments): string => __('parking.guests.reveal_heading', ['ref' => (string) ($arguments['ref'] ?? '')]))
            ->modalDescription(__('admin.parking.reveal.logged'))
            ->schema([
                Select::make('reason')->label(__('admin.parking.reveal.reason'))->options(RevealReason::options())->required(),
                Textarea::make('reason_text')->label(__('admin.parking.reveal.reason_text'))->maxLength(300)->helperText(__('admin.parking.reveal.logged')),
            ])
            ->action(function (array $data, array $arguments): void {
                abort_unless(self::canAccess(), 403);
                if (! Gate::allows('reveal', Vehicle::class)) {
                    Notification::make()->danger()->title(__('admin.parking.reveal.step_up'))->send();

                    return;
                }

                $analytics = app(GuestPermitAnalytics::class);
                $bidx = $analytics->bidxForRef((string) ($arguments['ref'] ?? ''));
                if ($bidx === null) {
                    Notification::make()->danger()->title(__('parking.guests.not_found'))->send();

                    return;
                }

                /** @var User $user */
                $user = auth()->user();
                try {
                    $r = app(RevealService::class)->revealObservedPlate($user, $bidx, RevealReason::from((string) $data['reason']), $data['reason_text'] ?? null);
                } catch (ParkingActionFailed $e) {
                    Notification::make()->danger()->title($e->label())->send();

                    return;
                }

                Notification::make()->warning()->persistent()
                    ->title(__('parking.guests.revealed', ['ref' => (string) $arguments['ref'], 'plate' => $r['plate']]))
                    ->body($r['registered'] ? __('parking.guests.revealed_registered') : null)
                    ->send();
            });
    }
}
