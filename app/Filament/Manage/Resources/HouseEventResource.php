<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources;

use App\Enums\HouseEventKind;
use App\Filament\Manage\Resources\Concerns\CommsResourceHelpers;
use App\Filament\Manage\Resources\HouseEventResource\Pages;
use App\Models\HouseEvent;
use App\Services\Comms\HouseEventService;
use App\Services\Comms\Push\HousePush;
use App\Tenancy\CurrentBuilding;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * "Notikumu kalendārs" administration (INFO-006): planned outages, meetings, BIS vote deadlines (with the BIS link),
 * maintenance visits (e.g. meter checks by stairwell), with an optional phone reminder before the start.
 * building_admin any scope; section_elder own stairwells. Entries are cancelled, never deleted (residents may have
 * planned around them). Writes through HouseEventService (policy, linter, audit).
 */
final class HouseEventResource extends Resource
{
    use CommsResourceHelpers;

    protected static ?string $model = HouseEvent::class;

    protected static ?string $slug = 'house-events';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 61;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string
    {
        return __('comms.admin.nav_group');
    }

    public static function getModelLabel(): string
    {
        return __('comms.admin.event');
    }

    public static function getPluralModelLabel(): string
    {
        return __('comms.admin.events');
    }

    public static function getNavigationLabel(): string
    {
        return __('comms.admin.events');
    }

    public static function canViewAny(): bool
    {
        return Gate::allows('manage', HouseEvent::class);
    }

    public static function getEloquentQuery(): Builder
    {
        return self::scopeForActor(parent::getEloquentQuery());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('starts_at', 'desc')
            ->description(fn (): string => CurrentBuilding::get()->settings->moduleEnabled('calendar') ? __('comms.admin.calendar_on') : __('comms.admin.calendar_off'))
            ->columns([
                TextColumn::make('starts_at')->label(__('comms.form.starts_at'))->dateTime('d.m.Y H:i', 'Europe/Riga')->sortable(),
                TextColumn::make('kind')->label(__('comms.form.kind'))->badge()->formatStateUsing(fn (HouseEventKind $state): string => $state->label()),
                TextColumn::make('title')->label(__('comms.form.title'))
                    ->getStateUsing(fn (HouseEvent $r): string => (string) $r->getTranslation('title', app()->getLocale()))->wrap(),
                TextColumn::make('section_id')->label(__('comms.form.scope'))->getStateUsing(fn (HouseEvent $r): string => self::scopeLabel($r->section_id)),
                TextColumn::make('remind_at')->label(__('comms.form.reminder'))->dateTime('d.m. H:i', 'Europe/Riga')->placeholder('–'),
                TextColumn::make('status')->label(__('comms.admin.status'))->badge()
                    ->getStateUsing(fn (HouseEvent $r): string => $r->cancelled_at !== null ? __('comms.admin.cancelled') : __('comms.admin.active'))
                    ->color(fn (HouseEvent $r): string => $r->cancelled_at !== null ? 'gray' : 'success'),
            ])
            ->headerActions([
                Action::make('create')
                    ->label(__('comms.admin.new_event'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => Gate::allows('create', HouseEvent::class))
                    ->schema(self::formSchema())
                    ->action(function (array $data, Action $action): void {
                        self::attempt($action, fn () => app(HouseEventService::class)->save(self::actor(), self::payload($data)), __('comms.admin.saved'));
                    }),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('comms.admin.edit'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (HouseEvent $record): bool => $record->cancelled_at === null && Gate::allows('update', $record))
                    ->fillForm(fn (HouseEvent $record): array => [
                        'kind' => $record->kind->value,
                        'section' => self::sectionToForm($record->section_id),
                        'title_lv' => $record->getTranslation('title', 'lv'),
                        'title_ru' => $record->getTranslation('title', 'ru'),
                        'body_lv' => $record->body !== null ? $record->getTranslation('body', 'lv') : null,
                        'body_ru' => $record->body !== null ? $record->getTranslation('body', 'ru') : null,
                        'starts_at' => self::rigaString($record->starts_at),
                        'ends_at' => self::rigaString($record->ends_at),
                        'link_url' => $record->link_url,
                        'remind_minutes' => (string) ($record->remind_at !== null ? (int) $record->remind_at->diffInMinutes($record->starts_at, true) : 0),
                    ])
                    ->schema(self::formSchema())
                    ->action(function (HouseEvent $record, array $data, Action $action): void {
                        self::attempt($action, fn () => app(HouseEventService::class)->save(self::actor(), self::payload($data), $record), __('comms.admin.saved'));
                    }),
                Action::make('cancel')
                    ->label(__('comms.admin.cancel_event'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (HouseEvent $record): bool => $record->cancelled_at === null && Gate::allows('update', $record))
                    ->action(function (HouseEvent $record, Action $action): void {
                        self::attempt($action, fn () => app(HouseEventService::class)->cancel(self::actor(), $record), __('comms.admin.cancelled'));
                    }),
            ]);
    }

    /**
     * @return list<Component|Field>
     */
    private static function formSchema(): array
    {
        $pushAvailable = HousePush::available(CurrentBuilding::get());

        return [
            Select::make('kind')->label(__('comms.form.kind'))->options(HouseEventKind::options())->required(),
            Select::make('section')->label(__('comms.form.scope'))->options(fn (): array => self::scopeOptions())->required()
                ->default(fn (): ?string => array_key_first(self::scopeOptions()) !== null ? (string) array_key_first(self::scopeOptions()) : null),
            TextInput::make('title_lv')->label(__('comms.form.title_lv'))->required()->maxLength(160),
            TextInput::make('title_ru')->label(__('comms.form.title_ru'))->required()->maxLength(160),
            Textarea::make('body_lv')->label(__('comms.form.details_lv'))->rows(3)->maxLength(2000),
            Textarea::make('body_ru')->label(__('comms.form.details_ru'))->rows(3)->maxLength(2000),
            DateTimePicker::make('starts_at')->label(__('comms.form.starts_at'))->required()->seconds(false),
            DateTimePicker::make('ends_at')->label(__('comms.form.ends_at'))->seconds(false)->after('starts_at'),
            TextInput::make('link_url')->label(__('comms.form.link'))->helperText(__('comms.form.link_help'))->maxLength(500)->url(),
            Select::make('remind_minutes')->label(__('comms.form.reminder'))
                ->options(collect(HouseEventService::REMINDERS)->mapWithKeys(fn (int $m): array => [(string) $m => __('comms.form.remind.'.$m)])->all())
                ->default('0')->required()
                ->helperText($pushAvailable ? __('comms.form.reminder_help') : __('comms.form.push_off')),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{kind: string, section_id: int|null, title_lv: string, title_ru: string, body_lv: string|null, body_ru: string|null, starts_at: string, ends_at: string|null, link_url: string|null, remind_minutes: int}
     */
    private static function payload(array $data): array
    {
        return [
            'kind' => (string) ($data['kind'] ?? 'other'),
            'section_id' => self::sectionFromForm($data['section'] ?? null),
            'title_lv' => (string) ($data['title_lv'] ?? ''),
            'title_ru' => (string) ($data['title_ru'] ?? ''),
            'body_lv' => isset($data['body_lv']) ? (string) $data['body_lv'] : null,
            'body_ru' => isset($data['body_ru']) ? (string) $data['body_ru'] : null,
            'starts_at' => (string) ($data['starts_at'] ?? ''),
            'ends_at' => isset($data['ends_at']) && $data['ends_at'] !== '' ? (string) $data['ends_at'] : null,
            'link_url' => isset($data['link_url']) && $data['link_url'] !== '' ? (string) $data['link_url'] : null,
            'remind_minutes' => (int) ($data['remind_minutes'] ?? 0),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListHouseEvents::route('/'),
        ];
    }
}
