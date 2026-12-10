<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources;

use App\Enums\HouseRequestCategory;
use App\Enums\HouseRequestPlace;
use App\Enums\HouseRequestStatus;
use App\Filament\Manage\Resources\Concerns\ElderSectionScope;
use App\Filament\Manage\Resources\HouseRequestResource\Pages;
use App\Models\HouseRequest;
use App\Models\Section;
use App\Models\User;
use App\Services\House\HousePhotoStore;
use App\Services\House\HouseRequestService;
use App\Tenancy\CurrentBuilding;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Requests to the manager (MGR-002) — building_admin (all) and section elders (their own stairwells): category,
 * stairwell, place, number of apartments affected ("Arī mani skar"), status, the manager's ticket number. The
 * reporter's private note and photo open in a modal (photo through a 5-minute signed URL, viewing audited).
 * Only building_admin marks "Pieteikts" (ticket number + date) and builds the ready-to-send LV text for the manager.
 * No reporter identity is shown anywhere; global search is off.
 */
final class HouseRequestResource extends Resource
{
    use ElderSectionScope;

    protected static ?string $model = HouseRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 25;

    protected static bool $isGloballySearchable = false;

    protected static ?string $slug = 'house-requests';

    public static function getNavigationGroup(): string
    {
        return __('admin.nav.structure');
    }

    public static function getModelLabel(): string
    {
        return __('house.admin.request.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('house.admin.request.plural');
    }

    public static function canViewAny(): bool
    {
        $building = CurrentBuilding::find();

        return $building !== null && $building->settings->moduleEnabled('requests') && Gate::allows('manageAny', HouseRequest::class);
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
        $count = self::getEloquentQuery()->where('status', HouseRequestStatus::New->value)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('section:id,number')->withCount('supports as apartments_count')) // UNIQUE(request, apartment): rows = apartments
            ->columns([
                TextColumn::make('category')->label(__('house.request.category'))->badge()
                    ->formatStateUsing(fn (HouseRequestCategory $state): string => $state->label()),
                TextColumn::make('section.number')->label(__('house.admin.stairwell'))
                    ->formatStateUsing(fn ($state): string => __('admin.section.short', ['n' => $state]))
                    ->placeholder(__('house.request.whole_house')),
                TextColumn::make('place')->label(__('house.request.place'))
                    ->formatStateUsing(fn (?HouseRequestPlace $state): string => $state?->label() ?? '')->visibleFrom('md'),
                TextColumn::make('floor')->label(__('house.request.floor'))->visibleFrom('md'),
                TextColumn::make('apartments_count')->label(__('house.admin.request.apartments'))->sortable(),
                TextColumn::make('status')->label(__('house.admin.status'))->badge()
                    ->formatStateUsing(fn (HouseRequestStatus $state): string => $state->label())
                    ->color(fn (HouseRequestStatus $state): string => match ($state) {
                        HouseRequestStatus::New => 'warning',
                        HouseRequestStatus::Reported, HouseRequestStatus::InProgress => 'info',
                        HouseRequestStatus::Resolved => 'success',
                        HouseRequestStatus::Closed => 'gray',
                    }),
                TextColumn::make('manager_ref')->label(__('house.admin.request.manager_ref'))
                    ->description(fn (HouseRequest $record): ?string => $record->reported_at?->format('d.m.Y')),
                IconColumn::make('has_photo')->label(__('house.admin.photo'))->boolean()
                    ->getStateUsing(fn (HouseRequest $record): bool => $record->hasPhoto())->falseIcon(null)->visibleFrom('md'),
                TextColumn::make('created_at')->label(__('house.admin.created'))->dateTime('d.m.Y', 'Europe/Riga')->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_open')->label(__('house.admin.open'))->default(true),
                SelectFilter::make('category')->label(__('house.request.category'))->options(HouseRequestCategory::options()),
                SelectFilter::make('status')->label(__('house.admin.status'))->options(HouseRequestStatus::options()),
            ])
            ->headerActions([
                Action::make('managerTextAll')
                    ->label(__('house.admin.request.text_all'))
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->visible(fn (): bool => Gate::allows('markReported', HouseRequest::class))
                    ->modalHeading(__('house.admin.request.text_heading'))
                    ->modalDescription(__('house.admin.request.text_help'))
                    ->modalContent(fn (): View => view('filament.manage.house.manager-text', [
                        'text' => self::managerText(HouseRequest::query()->where('status', HouseRequestStatus::New->value)->orderBy('created_at')->get()),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('common.close')),
                Action::make('create')
                    ->label(__('house.admin.request.create'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => Gate::allows('createAsStaff', HouseRequest::class))
                    ->schema([
                        Select::make('category')->label(__('house.request.category'))->options(HouseRequestCategory::options())->required(),
                        Select::make('section_id')->label(__('house.admin.stairwell'))->options(fn (): array => self::allowedSections())
                            ->placeholder(__('house.request.whole_house'))
                            ->required(fn (): bool => ! self::actor()->isBuildingAdmin(CurrentBuilding::get())),
                        Select::make('place')->label(__('house.request.place'))->options(HouseRequestPlace::options()),
                        TextInput::make('floor')->label(__('house.request.floor'))->numeric()->minValue(-2)->maxValue(40),
                        Textarea::make('details')->label(__('house.admin.request.details_staff'))->maxLength(500),
                    ])
                    ->action(function (array $data): void {
                        app(HouseRequestService::class)->createAsStaff(self::actor(), $data);
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
            ])
            ->recordActions([
                Action::make('details')
                    ->label(__('house.admin.details'))
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->visible(fn (HouseRequest $record): bool => Gate::allows('viewDetails', $record))
                    ->modalHeading(fn (HouseRequest $record): string => $record->category->label())
                    ->modalDescription(__('house.admin.details_help'))
                    ->modalContent(fn (HouseRequest $record): View => view('filament.manage.house.details', [
                        'details' => $record->details,
                        'photoUrl' => Gate::allows('viewPhoto', $record) ? HousePhotoStore::url('requests', $record->id) : null,
                        'note' => $record->publicNote(),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('common.close')),
                Action::make('markReported')
                    ->label(__('house.admin.request.mark_reported'))
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->visible(fn (HouseRequest $record): bool => $record->is_open && Gate::allows('markReported', $record))
                    ->fillForm(fn (HouseRequest $record): array => [
                        'manager_ref' => $record->manager_ref,
                        'reported_at' => $record->reported_at?->toDateString() ?? now('Europe/Riga')->toDateString(),
                    ])
                    ->schema([
                        TextInput::make('manager_ref')->label(__('house.admin.request.manager_ref'))->required()->maxLength(60),
                        DatePicker::make('reported_at')->label(__('house.admin.request.reported_at'))->required()->native(false)
                            ->displayFormat('d.m.Y')->maxDate(now('Europe/Riga')),
                    ])
                    ->action(function (HouseRequest $record, array $data): void {
                        app(HouseRequestService::class)->markReported(self::actor(), $record, (string) $data['manager_ref'], (string) $data['reported_at']);
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
                Action::make('status')
                    ->label(__('house.admin.status_change'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (HouseRequest $record): bool => Gate::allows('manage', $record))
                    ->fillForm(fn (HouseRequest $record): array => ['status' => $record->status === HouseRequestStatus::Reported ? null : $record->status->value])
                    ->schema([
                        Select::make('status')->label(__('house.admin.status'))->required()
                            ->options(collect(HouseRequestStatus::options())->except(HouseRequestStatus::Reported->value)->all()),
                    ])
                    ->action(function (HouseRequest $record, array $data): void {
                        app(HouseRequestService::class)->setStatus(self::actor(), $record, HouseRequestStatus::from((string) $data['status']));
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
                Action::make('note')
                    ->label(__('house.admin.note'))
                    ->icon(Heroicon::OutlinedMegaphone)
                    ->visible(fn (HouseRequest $record): bool => Gate::allows('manage', $record))
                    ->fillForm(fn (HouseRequest $record): array => [
                        'note_lv' => $record->getTranslation('public_note', 'lv', false),
                        'note_ru' => $record->getTranslation('public_note', 'ru', false),
                    ])
                    ->modalDescription(__('house.admin.note_help'))
                    ->schema([
                        Textarea::make('note_lv')->label(__('house.admin.note_lv'))->maxLength(300),
                        Textarea::make('note_ru')->label(__('house.admin.note_ru'))->maxLength(300),
                    ])
                    ->action(function (HouseRequest $record, array $data): void {
                        app(HouseRequestService::class)->setPublicNote(self::actor(), $record, $data['note_lv'] ?? null, $data['note_ru'] ?? null);
                        Notification::make()->success()->title(__('house.admin.saved'))->send();
                    }),
                Action::make('managerText')
                    ->label(__('house.admin.request.text_one'))
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->color('gray')
                    ->visible(fn (HouseRequest $record): bool => $record->is_open && Gate::allows('markReported', $record))
                    ->modalHeading(__('house.admin.request.text_heading'))
                    ->modalDescription(__('house.admin.request.text_help'))
                    ->modalContent(fn (HouseRequest $record): View => view('filament.manage.house.manager-text', [
                        'text' => self::managerText(collect([$record])),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('common.close')),
            ])
            ->emptyStateHeading(__('house.admin.request.empty'));
    }

    /**
     * @param  Collection<int, HouseRequest>  $requests
     */
    private static function managerText(Collection $requests): ?string
    {
        if ($requests->isEmpty()) {
            return null;
        }

        return app(HouseRequestService::class)->managerText(CurrentBuilding::get(), $requests);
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
            'index' => Pages\ListHouseRequests::route('/'),
        ];
    }
}
