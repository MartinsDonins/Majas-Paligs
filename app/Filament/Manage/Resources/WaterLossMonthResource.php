<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources;

use App\Filament\Manage\Resources\WaterLossMonthResource\Pages;
use App\Filament\Manage\Resources\WaterLossMonthResource\Widgets\WaterLossChart;
use App\Models\User;
use App\Models\WaterLossMonth;
use App\Services\House\WaterLossService;
use App\Tenancy\CurrentBuilding;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

/**
 * Water losses (WATER-001) — building_admin only: one row per month copied from the manager's bill (house meter, sum
 * of the apartment meters, the house's loss charge, billed apartments). The loss in m³ and the average per apartment
 * are computed; residents see the trend on /b/{slug}/water-loss. House aggregates only — no apartment data.
 */
final class WaterLossMonthResource extends Resource
{
    protected static ?string $model = WaterLossMonth::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static ?int $navigationSort = 46;

    protected static bool $isGloballySearchable = false;

    protected static ?string $slug = 'water-loss';

    public static function getNavigationGroup(): string
    {
        return __('admin.nav.heating');
    }

    public static function getModelLabel(): string
    {
        return __('house.admin.water.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('house.admin.water.plural');
    }

    public static function canViewAny(): bool
    {
        $building = CurrentBuilding::find();

        return $building !== null && $building->settings->moduleEnabled('water') && Gate::allows('create', WaterLossMonth::class);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * @return list<class-string>
     */
    public static function getWidgets(): array
    {
        return [WaterLossChart::class];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('period', 'desc')
            ->columns([
                TextColumn::make('period')->label(__('house.water.col.month'))->date('m.Y')->sortable(),
                TextColumn::make('house_m3')->label(__('house.water.col.house'))->numeric(1),
                TextColumn::make('apartments_m3')->label(__('house.water.col.apartments'))->numeric(1),
                TextColumn::make('loss_m3')->label(__('house.water.col.loss'))->numeric(1)
                    ->description(fn (WaterLossMonth $record): ?string => $record->lossPercent() !== null ? number_format((float) $record->lossPercent(), 1, ',', '').' %' : null),
                TextColumn::make('loss_eur')->label(__('house.admin.water.loss_eur'))->money('EUR'),
                TextColumn::make('apartments_count')->label(__('house.admin.water.apartments_count'))->visibleFrom('md'),
                TextColumn::make('per_apartment')->label(__('house.water.col.per_apartment'))
                    ->getStateUsing(fn (WaterLossMonth $record): string => number_format($record->perApartmentEur(), 2, ',', ' ').' €'),
                TextColumn::make('note')->label(__('house.admin.water.note'))->limit(40)->visibleFrom('lg'),
            ])
            ->headerActions([
                Action::make('create')
                    ->label(__('house.admin.water.create'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => Gate::allows('create', WaterLossMonth::class))
                    ->fillForm(fn (): array => [
                        'period' => now('Europe/Riga')->subMonth()->format('Y-m'),
                        'apartments_count' => WaterLossService::defaultApartments(),
                    ])
                    ->modalDescription(__('house.admin.water.form_help'))
                    ->schema(self::formSchema())
                    ->action(function (array $data): void {
                        app(WaterLossService::class)->save(self::actor(), $data);
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('house.admin.water.edit'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (WaterLossMonth $record): bool => Gate::allows('update', $record))
                    ->fillForm(fn (WaterLossMonth $record): array => [
                        'period' => $record->period->format('Y-m'),
                        'house_m3' => $record->house_m3,
                        'apartments_m3' => $record->apartments_m3,
                        'loss_eur' => $record->loss_eur,
                        'apartments_count' => $record->apartments_count,
                        'note' => $record->note,
                    ])
                    ->schema(self::formSchema())
                    ->action(function (WaterLossMonth $record, array $data): void {
                        app(WaterLossService::class)->save(self::actor(), $data, $record);
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
                Action::make('delete')
                    ->label(__('house.admin.water.delete'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->visible(fn (WaterLossMonth $record): bool => Gate::allows('delete', $record))
                    ->requiresConfirmation()
                    ->action(function (WaterLossMonth $record): void {
                        app(WaterLossService::class)->delete(self::actor(), $record);
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
            ])
            ->emptyStateHeading(__('house.water.empty'));
    }

    /**
     * @return list<Component|Field>
     */
    private static function formSchema(): array
    {
        return [
            TextInput::make('period')->label(__('house.admin.water.period'))->type('month')->required(),
            TextInput::make('house_m3')->label(__('house.admin.water.house_m3'))->numeric()->minValue(0)->required()->suffix('m³'),
            TextInput::make('apartments_m3')->label(__('house.admin.water.apartments_m3'))->numeric()->minValue(0)->required()->suffix('m³'),
            TextInput::make('loss_eur')->label(__('house.admin.water.loss_eur'))->numeric()->minValue(0)->required()->suffix('€')
                ->helperText(__('house.admin.water.loss_eur_help')),
            TextInput::make('apartments_count')->label(__('house.admin.water.apartments_count'))->integer()->minValue(1)->maxValue(5000)->required(),
            Textarea::make('note')->label(__('house.admin.water.note'))->maxLength(300)->helperText(__('house.admin.water.note_help')),
        ];
    }

    private static function actor(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListWaterLossMonths::route('/'),
        ];
    }
}
