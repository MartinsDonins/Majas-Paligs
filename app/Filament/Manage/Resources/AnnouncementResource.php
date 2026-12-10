<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources;

use App\Enums\AnnouncementCategory;
use App\Enums\AnnouncementKind;
use App\Filament\Manage\Resources\AnnouncementResource\Pages;
use App\Filament\Manage\Resources\Concerns\CommsResourceHelpers;
use App\Models\Announcement;
use App\Services\Comms\AnnouncementService;
use App\Services\Comms\Push\HousePush;
use App\Tenancy\CurrentBuilding;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * "Paziņojumu dēlis" administration (INFO-004) + the "Jaunajiem kaimiņiem" page (INFO-002): building_admin writes
 * for the whole house or a stairwell, a section_elder for their own stairwell(s) only (house-wide rows are read-only
 * for them). LV + RU text, category, pin, publish now / later / draft, expiry, "send to phones". The list shows how
 * many people opened a notice — a number, never who. Writes go through AnnouncementService (policy, linter, audit).
 */
final class AnnouncementResource extends Resource
{
    use CommsResourceHelpers;

    protected static ?string $model = Announcement::class;

    protected static ?string $slug = 'announcements';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 60;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string
    {
        return __('comms.admin.nav_group');
    }

    public static function getModelLabel(): string
    {
        return __('comms.admin.announcement');
    }

    public static function getPluralModelLabel(): string
    {
        return __('comms.admin.announcements');
    }

    public static function getNavigationLabel(): string
    {
        return __('comms.admin.announcements');
    }

    public static function canViewAny(): bool
    {
        return Gate::allows('manage', Announcement::class);
    }

    public static function getEloquentQuery(): Builder
    {
        return self::scopeForActor(parent::getEloquentQuery()->where('kind', AnnouncementKind::Notice->value)->withCount('reads'));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->description(fn (): string => CurrentBuilding::get()->settings->moduleEnabled('announcements') ? __('comms.admin.board_on') : __('comms.admin.board_off'))
            ->columns([
                TextColumn::make('title')->label(__('comms.form.title'))
                    ->getStateUsing(fn (Announcement $r): string => (string) $r->getTranslation('title', app()->getLocale()))
                    ->wrap(),
                TextColumn::make('category')->label(__('comms.form.category'))->badge()
                    ->formatStateUsing(fn (AnnouncementCategory $state): string => $state->label()),
                TextColumn::make('section_id')->label(__('comms.form.scope'))
                    ->getStateUsing(fn (Announcement $r): string => self::scopeLabel($r->section_id)),
                TextColumn::make('published_at')->label(__('comms.form.published_at'))->dateTime('d.m.Y H:i', 'Europe/Riga')
                    ->placeholder(__('comms.admin.draft'))->sortable(),
                TextColumn::make('expires_at')->label(__('comms.form.expires_at'))->dateTime('d.m.Y', 'Europe/Riga')->placeholder('–'),
                IconColumn::make('pinned')->label(__('comms.form.pinned'))->boolean(),
                TextColumn::make('reads')->label(__('comms.admin.reads'))
                    ->getStateUsing(fn (Announcement $r): int => $r->readCount()),
            ])
            ->headerActions([
                Action::make('create')
                    ->label(__('comms.admin.new_announcement'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => Gate::allows('create', Announcement::class))
                    ->schema(self::formSchema())
                    ->action(function (array $data, Action $action): void {
                        self::attempt($action, fn () => app(AnnouncementService::class)->save(self::actor(), self::payload($data)), __('comms.admin.saved'));
                    }),
                Action::make('welcome')
                    ->label(__('comms.welcome.title'))
                    ->icon(Heroicon::OutlinedHandRaised)
                    ->visible(fn (): bool => Gate::allows('editWelcome', Announcement::class))
                    ->modalDescription(__('comms.admin.welcome_help'))
                    ->fillForm(function (): array {
                        $page = AnnouncementService::welcome();

                        return [
                            'title_lv' => $page?->getTranslation('title', 'lv') ?? __('comms.welcome.title', locale: 'lv'),
                            'title_ru' => $page?->getTranslation('title', 'ru') ?? __('comms.welcome.title', locale: 'ru'),
                            'body_lv' => $page?->getTranslation('body', 'lv') ?? __('comms.welcome.template', locale: 'lv'),
                            'body_ru' => $page?->getTranslation('body', 'ru') ?? __('comms.welcome.template', locale: 'ru'),
                        ];
                    })
                    ->schema([
                        TextInput::make('title_lv')->label(__('comms.form.title_lv'))->required()->maxLength(160),
                        TextInput::make('title_ru')->label(__('comms.form.title_ru'))->required()->maxLength(160),
                        Textarea::make('body_lv')->label(__('comms.form.body_lv'))->required()->rows(12)->maxLength(8000),
                        Textarea::make('body_ru')->label(__('comms.form.body_ru'))->required()->rows(12)->maxLength(8000),
                    ])
                    ->action(function (array $data, Action $action): void {
                        self::attempt($action, fn () => app(AnnouncementService::class)->saveWelcome(self::actor(),
                            (string) $data['title_lv'], (string) $data['title_ru'], (string) $data['body_lv'], (string) $data['body_ru']), __('comms.admin.saved'));
                    }),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('comms.admin.edit'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (Announcement $record): bool => Gate::allows('update', $record))
                    ->fillForm(fn (Announcement $record): array => [
                        'category' => $record->category->value,
                        'section' => self::sectionToForm($record->section_id),
                        'title_lv' => $record->getTranslation('title', 'lv'),
                        'title_ru' => $record->getTranslation('title', 'ru'),
                        'body_lv' => $record->getTranslation('body', 'lv'),
                        'body_ru' => $record->getTranslation('body', 'ru'),
                        'pinned' => $record->pinned,
                        'publish' => $record->published_at !== null,
                        'published_at' => self::rigaString($record->published_at),
                        'expires_at' => self::rigaString($record->expires_at),
                        'push' => $record->push_requested,
                    ])
                    ->schema(self::formSchema())
                    ->action(function (Announcement $record, array $data, Action $action): void {
                        self::attempt($action, fn () => app(AnnouncementService::class)->save(self::actor(), self::payload($data), $record), __('comms.admin.saved'));
                    }),
                Action::make('delete')
                    ->label(__('comms.admin.delete'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Announcement $record): bool => Gate::allows('delete', $record))
                    ->action(function (Announcement $record, Action $action): void {
                        self::attempt($action, fn () => app(AnnouncementService::class)->delete(self::actor(), $record), __('comms.admin.deleted'));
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
            Select::make('category')->label(__('comms.form.category'))->options(AnnouncementCategory::options())->default('general')->required(),
            Select::make('section')->label(__('comms.form.scope'))->options(fn (): array => self::scopeOptions())->required()
                ->default(fn (): ?string => array_key_first(self::scopeOptions()) !== null ? (string) array_key_first(self::scopeOptions()) : null),
            TextInput::make('title_lv')->label(__('comms.form.title_lv'))->required()->maxLength(160),
            TextInput::make('title_ru')->label(__('comms.form.title_ru'))->required()->maxLength(160),
            Textarea::make('body_lv')->label(__('comms.form.body_lv'))->required()->rows(6)->maxLength(4000)->helperText(__('comms.form.no_codes')),
            Textarea::make('body_ru')->label(__('comms.form.body_ru'))->required()->rows(6)->maxLength(4000),
            Toggle::make('pinned')->label(__('comms.form.pinned')),
            Toggle::make('publish')->label(__('comms.form.publish'))->default(true)->live(),
            // Riga wall-clock strings in and out; AnnouncementService converts Riga → UTC.
            DateTimePicker::make('published_at')->label(__('comms.form.published_at_later'))->seconds(false)
                ->visible(fn (Get $get): bool => (bool) $get('publish')),
            DateTimePicker::make('expires_at')->label(__('comms.form.expires_at'))->seconds(false),
            Toggle::make('push')->label(__('comms.form.push'))
                ->helperText($pushAvailable ? __('comms.form.push_help') : __('comms.form.push_off'))
                ->disabled(! $pushAvailable),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{category: string, section_id: int|null, title_lv: string, title_ru: string, body_lv: string, body_ru: string, pinned: bool, publish: bool, published_at: string|null, expires_at: string|null, push: bool}
     */
    private static function payload(array $data): array
    {
        return [
            'category' => (string) ($data['category'] ?? 'general'),
            'section_id' => self::sectionFromForm($data['section'] ?? null),
            'title_lv' => (string) ($data['title_lv'] ?? ''),
            'title_ru' => (string) ($data['title_ru'] ?? ''),
            'body_lv' => (string) ($data['body_lv'] ?? ''),
            'body_ru' => (string) ($data['body_ru'] ?? ''),
            'pinned' => (bool) ($data['pinned'] ?? false),
            'publish' => (bool) ($data['publish'] ?? true),
            'published_at' => isset($data['published_at']) && $data['published_at'] !== '' ? (string) $data['published_at'] : null,
            'expires_at' => isset($data['expires_at']) && $data['expires_at'] !== '' ? (string) $data['expires_at'] : null,
            'push' => (bool) ($data['push'] ?? false),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAnnouncements::route('/'),
        ];
    }
}
