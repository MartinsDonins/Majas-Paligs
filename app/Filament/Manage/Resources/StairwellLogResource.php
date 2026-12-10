<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources;

use App\Enums\StairwellLogKind;
use App\Filament\Manage\Resources\Concerns\ElderSectionScope;
use App\Filament\Manage\Resources\StairwellLogResource\Pages;
use App\Models\Section;
use App\Models\StairwellLogEntry;
use App\Models\User;
use App\Services\House\HousePhotoStore;
use App\Services\House\StairwellLogService;
use App\Tenancy\CurrentBuilding;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Stairwell log (INFO-011) — building_admin (all stairwells) and section elders (their own): kind, stairwell, floor,
 * time, open / resolved, photo. Staff resolve entries, write the public LV/RU note residents see and — for found /
 * lost items only — approve the photo for the stairwell after checking it shows no people. The reporter's note and
 * an unapproved photo open in a modal (signed URL, viewing audited). No reporter identity is shown.
 */
final class StairwellLogResource extends Resource
{
    use ElderSectionScope;

    protected static ?string $model = StairwellLogEntry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?int $navigationSort = 26;

    protected static bool $isGloballySearchable = false;

    protected static ?string $slug = 'stairwell-log';

    public static function getNavigationGroup(): string
    {
        return __('admin.nav.structure');
    }

    public static function getModelLabel(): string
    {
        return __('house.admin.log.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('house.admin.log.plural');
    }

    public static function canViewAny(): bool
    {
        $building = CurrentBuilding::find();

        return $building !== null && $building->settings->moduleEnabled('stairwell_log') && Gate::allows('manageAny', StairwellLogEntry::class);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return self::limitToElderSections(parent::getEloquentQuery(), 'section_id');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = self::getEloquentQuery()->whereNull('resolved_at')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('occurred_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('section:id,number'))
            ->columns([
                TextColumn::make('kind')->label(__('house.log.kind'))->badge()
                    ->formatStateUsing(fn (StairwellLogKind $state): string => $state->label()),
                TextColumn::make('section.number')->label(__('house.admin.stairwell'))
                    ->formatStateUsing(fn ($state): string => __('admin.section.short', ['n' => $state])),
                TextColumn::make('floor')->label(__('house.request.floor')),
                TextColumn::make('occurred_at')->label(__('house.log.when'))->dateTime('d.m.Y H:i', 'Europe/Riga')->sortable(),
                IconColumn::make('open')->label(__('house.admin.open'))->boolean()
                    ->getStateUsing(fn (StairwellLogEntry $record): bool => $record->isOpen())
                    ->trueIcon(Heroicon::OutlinedClock)->trueColor('warning')->falseIcon(Heroicon::OutlinedCheckCircle)->falseColor('success'),
                IconColumn::make('has_photo')->label(__('house.admin.photo'))->boolean()
                    ->getStateUsing(fn (StairwellLogEntry $record): bool => $record->hasPhoto())->falseIcon(null),
                IconColumn::make('photo_public')->label(__('house.admin.log.photo_public'))->boolean()->falseIcon(null)->visibleFrom('md'),
            ])
            ->filters([
                TernaryFilter::make('open')->label(__('house.admin.open'))->default(true)
                    ->queries(
                        true: fn (Builder $q) => $q->whereNull('resolved_at'),
                        false: fn (Builder $q) => $q->whereNotNull('resolved_at'),
                        blank: fn (Builder $q) => $q,
                    ),
                SelectFilter::make('kind')->label(__('house.log.kind'))->options(StairwellLogKind::options()),
                SelectFilter::make('section_id')->label(__('house.admin.stairwell'))->options(fn (): array => self::allowedSections()),
            ])
            ->headerActions([
                Action::make('create')
                    ->label(__('house.admin.log.create'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => Gate::allows('createAsStaff', StairwellLogEntry::class))
                    ->schema([
                        Select::make('section_id')->label(__('house.admin.stairwell'))->options(fn (): array => self::allowedSections())->required(),
                        Select::make('kind')->label(__('house.log.kind'))->options(StairwellLogKind::options())->required()->live(),
                        TextInput::make('floor')->label(__('house.request.floor'))->numeric()->minValue(-2)->maxValue(40),
                        Textarea::make('details')->label(__('house.log.details'))->maxLength(500)
                            ->visible(fn (Get $get): bool => $get('kind') !== StairwellLogKind::CodeOnWall->value)
                            ->helperText(__('house.log.details_help')),
                    ])
                    ->action(function (array $data): void {
                        app(StairwellLogService::class)->createAsStaff(self::actor(), (int) $data['section_id'], $data);
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
            ])
            ->recordActions([
                Action::make('details')
                    ->label(__('house.admin.details'))
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->visible(fn (StairwellLogEntry $record): bool => Gate::allows('viewDetails', $record))
                    ->modalHeading(fn (StairwellLogEntry $record): string => $record->kind->label())
                    ->modalDescription(__('house.admin.details_help'))
                    ->modalContent(fn (StairwellLogEntry $record): View => view('filament.manage.house.details', [
                        'details' => $record->details,
                        'photoUrl' => Gate::allows('viewPhoto', $record) ? HousePhotoStore::url('log', $record->id) : null,
                        'note' => $record->publicNote(),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('common.close')),
                Action::make('note')
                    ->label(__('house.admin.note'))
                    ->icon(Heroicon::OutlinedMegaphone)
                    ->visible(fn (StairwellLogEntry $record): bool => Gate::allows('manage', $record))
                    ->fillForm(fn (StairwellLogEntry $record): array => [
                        'note_lv' => $record->getTranslation('public_note', 'lv', false),
                        'note_ru' => $record->getTranslation('public_note', 'ru', false),
                    ])
                    ->modalDescription(__('house.admin.note_help'))
                    ->schema([
                        Textarea::make('note_lv')->label(__('house.admin.note_lv'))->maxLength(300),
                        Textarea::make('note_ru')->label(__('house.admin.note_ru'))->maxLength(300),
                    ])
                    ->action(function (StairwellLogEntry $record, array $data): void {
                        app(StairwellLogService::class)->setPublicNote(self::actor(), $record, $data['note_lv'] ?? null, $data['note_ru'] ?? null);
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
                Action::make('photoPublic')
                    ->label(fn (StairwellLogEntry $record): string => $record->photo_public ? __('house.admin.log.photo_hide') : __('house.admin.log.photo_show'))
                    ->icon(Heroicon::OutlinedPhoto)
                    ->color('warning')
                    ->visible(fn (StairwellLogEntry $record): bool => $record->kind->allowsPublicPhoto() && $record->hasPhoto() && Gate::allows('manage', $record))
                    ->requiresConfirmation()
                    ->modalDescription(fn (StairwellLogEntry $record): string => $record->photo_public ? __('house.admin.log.photo_hide_help') : __('house.admin.log.photo_show_help'))
                    ->action(function (StairwellLogEntry $record): void {
                        app(StairwellLogService::class)->setPhotoPublic(self::actor(), $record, ! $record->photo_public);
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
                Action::make('resolve')
                    ->label(__('house.admin.log.resolve'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (StairwellLogEntry $record): bool => $record->isOpen() && Gate::allows('manage', $record))
                    ->requiresConfirmation()
                    ->action(function (StairwellLogEntry $record): void {
                        app(StairwellLogService::class)->resolve(self::actor(), $record);
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
                Action::make('reopen')
                    ->label(__('house.admin.log.reopen'))
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->visible(fn (StairwellLogEntry $record): bool => ! $record->isOpen() && Gate::allows('manage', $record))
                    ->action(function (StairwellLogEntry $record): void {
                        app(StairwellLogService::class)->reopen(self::actor(), $record);
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
            ])
            ->emptyStateHeading(__('house.admin.log.empty'));
    }

    /**
     * @return array<int, string>
     */
    private static function allowedSections(): array
    {
        $user = self::actor();
        $building = CurrentBuilding::get();

        return Section::query()
            ->when(! $user->isBuildingAdmin($building), fn (Builder $q) => $q->whereIn('id', $user->elderSectionIds($building)))
            ->orderBy('number')->pluck('number', 'id')
            ->map(fn ($n): string => __('admin.section.short', ['n' => $n]))->all();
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
            'index' => Pages\ListStairwellLogEntries::route('/'),
        ];
    }
}
