<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources;

use App\Enums\ParkingReportCategory;
use App\Enums\ParkingReportStatus;
use App\Enums\RevealReason;
use App\Filament\Manage\Resources\Concerns\ParkingStaff;
use App\Filament\Manage\Resources\ParkingReportResource\Pages;
use App\Models\ParkingReport;
use App\Services\Parking\ParkingActionFailed;
use App\Services\Parking\ParkingReportService;
use App\Services\Parking\RevealService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * "Ziņojumi" — the round 5 report queue (PARK-020 / PARK-021): problem reports and owner notices, one row per car,
 * category and day ("+1" counts). parking_officer / building_admin only (gate L1). The list shows a group ref (never a
 * plate), category, place, counts, photo and status; "Ziņotāji" (apartment numbers, audited with the reporters as data
 * subjects), "Rādīt numuru" (RevealService: fresh step-up, reason, shared cap, audit) and the manager CSV (signed
 * 10-minute URL + step-up; no reporter identities, plates only on rows forwarded to the manager). Global search is off.
 */
final class ParkingReportResource extends Resource
{
    use ParkingStaff;

    protected static ?string $model = ParkingReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 54;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string
    {
        return __('admin.nav.parking');
    }

    public static function getModelLabel(): string
    {
        return __('neighbours.admin.report.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('neighbours.admin.report.plural');
    }

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', ParkingReport::class);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('report_day')->label(__('neighbours.admin.report.day'))->date('d.m.Y')->sortable(),
                TextColumn::make('ref')->label(__('neighbours.admin.report.ref'))->fontFamily('mono')
                    ->getStateUsing(fn (ParkingReport $record): string => $record->groupRef()),
                TextColumn::make('category')->label(__('neighbours.admin.report.category'))
                    ->formatStateUsing(fn (ParkingReportCategory $state): string => $state->label()),
                TextColumn::make('place')->label(__('neighbours.admin.report.place'))->limit(40)->placeholder('—'),
                TextColumn::make('reports_count')->label(__('neighbours.admin.report.reports'))->numeric()->sortable(),
                TextColumn::make('owner_notices')->label(__('neighbours.admin.report.notices'))->numeric()->sortable(),
                IconColumn::make('photo')->label(__('admin.parking.sighting.photo'))->boolean()
                    ->getStateUsing(fn (ParkingReport $record): bool => $record->hasPhoto())->falseIcon(null),
                TextColumn::make('status')->label(__('neighbours.admin.report.status'))->badge()
                    ->formatStateUsing(fn (ParkingReportStatus $state): string => $state->label())
                    ->color(fn (ParkingReportStatus $state): string => match ($state) {
                        ParkingReportStatus::New => 'warning',
                        ParkingReportStatus::Forwarded, ParkingReportStatus::WarningPlaced => 'info',
                        default => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('neighbours.admin.report.status'))->options(ParkingReportStatus::options()),
                SelectFilter::make('category')->label(__('neighbours.admin.report.category'))->options(ParkingReportCategory::options()),
            ])
            ->recordActions([
                Action::make('setStatus')
                    ->label(__('neighbours.admin.report.set_status'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->visible(fn (ParkingReport $record): bool => Gate::allows('update', $record))
                    ->fillForm(fn (ParkingReport $record): array => ['status' => $record->status->value])
                    ->schema([
                        Select::make('status')->label(__('neighbours.admin.report.status'))->options(ParkingReportStatus::options())->required(),
                    ])
                    ->action(function (ParkingReport $record, array $data): void {
                        Gate::authorize('update', $record);
                        app(ParkingReportService::class)->setStatus(self::actor(), $record, ParkingReportStatus::from((string) $data['status']));
                        Notification::make()->success()->title(__('admin.parking.saved'))->send();
                    }),
                Action::make('photo')
                    ->label(__('admin.parking.sighting.photo'))
                    ->icon(Heroicon::OutlinedPhoto)
                    ->visible(fn (ParkingReport $record): bool => $record->hasPhoto() && Gate::allows('photo', $record))
                    ->url(fn (ParkingReport $record): string => ParkingReportService::photoUrl($record))
                    ->openUrlInNewTab(),
                Action::make('note')
                    ->label(__('neighbours.admin.report.note'))
                    ->icon(Heroicon::OutlinedChatBubbleBottomCenterText)
                    ->color('gray')
                    ->visible(fn (ParkingReport $record): bool => $record->note !== null && Gate::allows('view', $record))
                    ->modalHeading(__('neighbours.admin.report.note'))
                    ->modalSubmitAction(false)
                    ->modalContent(fn (ParkingReport $record): HtmlString => new HtmlString('<p class="text-sm whitespace-pre-line" data-testid="report-note">'.e((string) $record->note).'</p>')),
                Action::make('reporters')
                    ->label(__('neighbours.admin.report.reporters'))
                    ->icon(Heroicon::OutlinedUsers)
                    ->color('gray')
                    ->visible(fn (ParkingReport $record): bool => Gate::allows('reporters', $record))
                    ->requiresConfirmation()
                    ->modalDescription(__('neighbours.admin.report.reporters_logged'))
                    ->action(function (ParkingReport $record): void {
                        Gate::authorize('reporters', $record);
                        $rows = app(ParkingReportService::class)->reporters(self::actor(), $record);
                        $lines = array_map(static fn (array $r): string => __('admin.apartment.short', ['n' => $r['apartment']]).' · '.__('neighbours.admin.report.via.'.$r['via']).' · '.$r['at'], $rows);
                        Notification::make()->info()->persistent()
                            ->title(__('neighbours.admin.report.reporters'))
                            ->body(implode("\n", $lines))
                            ->send();
                    }),
                Action::make('reveal')
                    ->label(__('admin.parking.reveal.action'))
                    ->icon(Heroicon::OutlinedEye)
                    ->color('warning')
                    ->visible(fn (ParkingReport $record): bool => Gate::allows('view', $record))
                    ->modalDescription(__('admin.parking.reveal.logged'))
                    ->schema(self::reasonFields())
                    ->action(function (ParkingReport $record, array $data): void {
                        if (! Gate::allows('reveal', $record)) {
                            Notification::make()->danger()->title(__('admin.parking.reveal.step_up'))->send();

                            return;
                        }
                        try {
                            $r = app(RevealService::class)->revealReport(self::actor(), $record, RevealReason::from((string) $data['reason']), $data['reason_text'] ?? null);
                        } catch (ParkingActionFailed $e) {
                            Notification::make()->danger()->title($e->label())->send();

                            return;
                        }
                        Notification::make()->warning()->persistent()
                            ->title(__('neighbours.admin.report.revealed', ['plate' => $r['plate']]))
                            ->body($r['registered'] ? __('neighbours.admin.report.revealed_registered') : __('neighbours.admin.report.revealed_unknown'))
                            ->send();
                    }),
            ]);
    }

    /**
     * @return list<Select|Textarea>
     */
    public static function reasonFields(): array
    {
        return [
            Select::make('reason')->label(__('admin.parking.reveal.reason'))->options(RevealReason::options())->required(),
            Textarea::make('reason_text')->label(__('admin.parking.reveal.reason_text'))->maxLength(300)
                ->helperText(__('admin.parking.reveal.logged')),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListParkingReports::route('/'),
        ];
    }
}
