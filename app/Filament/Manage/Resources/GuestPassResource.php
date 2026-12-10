<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources;

use App\Enums\RevealReason;
use App\Filament\Manage\Resources\Concerns\ParkingStaff;
use App\Filament\Manage\Resources\GuestPassResource\Pages;
use App\Models\GuestPass;
use App\Services\Parking\GuestPassService;
use App\Services\Parking\GuestPermitAnalytics;
use App\Services\Parking\ParkingActionFailed;
use App\Services\Parking\RevealService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * "Viesu caurlaides" (PARK-022, round 5) — digital guest passes for parking_officer / building_admin (gate L1). The
 * list shows the car as the same "G-…" ref the guest analytics uses (never a plate), the issuing apartment, hours
 * and the validity window; "Rādīt numuru" goes through RevealService (fresh step-up, reason, shared cap, audit, the
 * apartment's members are told); "Beigt" ends a pass early. Global search is off.
 */
final class GuestPassResource extends Resource
{
    use ParkingStaff;

    protected static ?string $model = GuestPass::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static ?int $navigationSort = 55;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string
    {
        return __('admin.nav.parking');
    }

    public static function getModelLabel(): string
    {
        return __('neighbours.admin.pass.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('neighbours.admin.pass.plural');
    }

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', GuestPass::class);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('starts_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('apartment:id,building_id,number'))
            ->columns([
                TextColumn::make('ref')->label(__('neighbours.admin.pass.ref'))->fontFamily('mono')
                    ->getStateUsing(fn (GuestPass $record): string => GuestPermitAnalytics::ref((int) $record->building_id, (string) $record->plate_bidx)),
                TextColumn::make('apartment.number')->label(__('admin.apartment.number')),
                TextColumn::make('hours')->label(__('neighbours.admin.pass.hours'))->numeric(),
                TextColumn::make('starts_at')->label(__('neighbours.admin.pass.from'))->dateTime('d.m.Y H:i', 'Europe/Riga')->sortable(),
                TextColumn::make('until')->label(__('neighbours.admin.pass.until'))
                    ->getStateUsing(fn (GuestPass $record): string => $record->endsEffectively()->timezone('Europe/Riga')->format('d.m.Y H:i')),
                TextColumn::make('state')->label(__('neighbours.admin.pass.state'))->badge()
                    ->getStateUsing(fn (GuestPass $record): string => __('neighbours.admin.pass.'.($record->isActive() ? 'active' : 'over')))
                    ->color(fn (GuestPass $record): string => $record->isActive() ? 'success' : 'gray'),
            ])
            ->filters([
                TernaryFilter::make('active')->label(__('neighbours.admin.pass.active'))->default(true)
                    ->queries(
                        true: fn (Builder $q) => $q->whereNull('ended_at')->where('starts_at', '<=', now())->where('ends_at', '>', now()),
                        false: fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereNotNull('ended_at')->orWhere('ends_at', '<=', now())),
                        blank: fn (Builder $q) => $q,
                    ),
            ])
            ->recordActions([
                Action::make('reveal')
                    ->label(__('admin.parking.reveal.action'))
                    ->icon(Heroicon::OutlinedEye)
                    ->color('warning')
                    ->visible(fn (GuestPass $record): bool => Gate::allows('view', $record) && Gate::allows('viewAny', GuestPass::class))
                    ->modalDescription(__('admin.parking.reveal.logged'))
                    ->schema(ParkingReportResource::reasonFields())
                    ->action(function (GuestPass $record, array $data): void {
                        if (! Gate::allows('reveal', $record)) {
                            Notification::make()->danger()->title(__('admin.parking.reveal.step_up'))->send();

                            return;
                        }
                        try {
                            $plate = app(RevealService::class)->revealGuestPass(self::actor(), $record, RevealReason::from((string) $data['reason']), $data['reason_text'] ?? null);
                        } catch (ParkingActionFailed $e) {
                            Notification::make()->danger()->title($e->label())->send();

                            return;
                        }
                        Notification::make()->warning()->persistent()
                            ->title(__('neighbours.admin.pass.revealed', ['plate' => $plate]))
                            ->send();
                    }),
                Action::make('end')
                    ->label(__('neighbours.pass.end'))
                    ->icon(Heroicon::OutlinedStopCircle)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->visible(fn (GuestPass $record): bool => $record->isActive() && Gate::allows('end', $record))
                    ->action(function (GuestPass $record): void {
                        Gate::authorize('end', $record);
                        app(GuestPassService::class)->end(self::actor(), $record, null);
                        Notification::make()->success()->title(__('admin.parking.saved'))->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListGuestPasses::route('/'),
        ];
    }
}
