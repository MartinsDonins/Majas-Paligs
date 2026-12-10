<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources;

use App\Filament\Manage\Resources\Concerns\CommsResourceHelpers;
use App\Filament\Manage\Resources\PollResource\Pages;
use App\Models\Poll;
use App\Models\PollOption;
use App\Services\Comms\PollService;
use App\Services\Comms\Push\HousePush;
use App\Tenancy\CurrentBuilding;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * "Aptaujas" administration (INFO-010): non-binding polls with 2–8 LV + RU options, opening and closing time, an
 * early "Slēgt". Options are frozen after the first vote. Results = counts per option (who voted is never shown).
 * building_admin any scope; section_elder own stairwells. Writes through PollService (policy, linter, audit).
 */
final class PollResource extends Resource
{
    use CommsResourceHelpers;

    protected static ?string $model = Poll::class;

    protected static ?string $slug = 'polls';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 62;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string
    {
        return __('comms.admin.nav_group');
    }

    public static function getModelLabel(): string
    {
        return __('comms.admin.poll');
    }

    public static function getPluralModelLabel(): string
    {
        return __('comms.admin.polls');
    }

    public static function getNavigationLabel(): string
    {
        return __('comms.admin.polls');
    }

    public static function canViewAny(): bool
    {
        return Gate::allows('manage', Poll::class);
    }

    public static function getEloquentQuery(): Builder
    {
        return self::scopeForActor(parent::getEloquentQuery()->withCount('votes'));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('opens_at', 'desc')
            ->description(fn (): string => CurrentBuilding::get()->settings->moduleEnabled('polls') ? __('comms.admin.polls_on') : __('comms.admin.polls_off'))
            ->columns([
                TextColumn::make('question')->label(__('comms.form.question'))
                    ->getStateUsing(fn (Poll $r): string => (string) $r->getTranslation('question', app()->getLocale()))->wrap(),
                TextColumn::make('section_id')->label(__('comms.form.scope'))->getStateUsing(fn (Poll $r): string => self::scopeLabel($r->section_id)),
                TextColumn::make('opens_at')->label(__('comms.form.opens_at'))->dateTime('d.m.Y H:i', 'Europe/Riga')->sortable(),
                TextColumn::make('closes_at')->label(__('comms.form.closes_at'))->dateTime('d.m.Y H:i', 'Europe/Riga'),
                TextColumn::make('state')->label(__('comms.admin.status'))->badge()
                    ->getStateUsing(fn (Poll $r): string => $r->isClosed() ? __('comms.admin.poll_closed') : ($r->isOpen() ? __('comms.admin.poll_open') : __('comms.admin.poll_planned')))
                    ->color(fn (Poll $r): string => $r->isClosed() ? 'gray' : ($r->isOpen() ? 'success' : 'warning')),
                TextColumn::make('votes_count')->label(__('comms.admin.answers')),
            ])
            ->headerActions([
                Action::make('create')
                    ->label(__('comms.admin.new_poll'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => Gate::allows('create', Poll::class))
                    ->modalDescription(__('comms.poll.not_official'))
                    ->schema(self::formSchema())
                    ->action(function (array $data, Action $action): void {
                        self::attempt($action, fn () => app(PollService::class)->save(self::actor(), self::payload($data)), __('comms.admin.saved'));
                    }),
            ])
            ->recordActions([
                Action::make('results')
                    ->label(__('comms.poll.results'))
                    ->icon(Heroicon::OutlinedChartBar)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('comms.admin.close_modal'))
                    ->modalContent(fn (Poll $record) => view('filament.manage.poll-results', ['results' => app(PollService::class)->results($record)])),
                Action::make('edit')
                    ->label(__('comms.admin.edit'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (Poll $record): bool => ! $record->isClosed() && Gate::allows('update', $record))
                    ->fillForm(fn (Poll $record): array => [
                        'section' => self::sectionToForm($record->section_id),
                        'question_lv' => $record->getTranslation('question', 'lv'),
                        'question_ru' => $record->getTranslation('question', 'ru'),
                        'body_lv' => $record->body !== null ? $record->getTranslation('body', 'lv') : null,
                        'body_ru' => $record->body !== null ? $record->getTranslation('body', 'ru') : null,
                        'opens_at' => self::rigaString($record->opens_at),
                        'closes_at' => self::rigaString($record->closes_at),
                        'options' => $record->options()->get()->map(fn (PollOption $o): array => ['lv' => $o->getTranslation('label', 'lv'), 'ru' => $o->getTranslation('label', 'ru')])->all(),
                        'push' => $record->push_requested,
                    ])
                    ->schema(self::formSchema())
                    ->action(function (Poll $record, array $data, Action $action): void {
                        self::attempt($action, fn () => app(PollService::class)->save(self::actor(), self::payload($data), $record), __('comms.admin.saved'));
                    }),
                Action::make('close')
                    ->label(__('comms.admin.close_poll'))
                    ->icon(Heroicon::OutlinedLockClosed)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (Poll $record): bool => Gate::allows('close', $record))
                    ->action(function (Poll $record, Action $action): void {
                        self::attempt($action, fn () => app(PollService::class)->close(self::actor(), $record), __('comms.admin.poll_closed'));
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
            Select::make('section')->label(__('comms.form.scope'))->options(fn (): array => self::scopeOptions())->required()
                ->default(fn (): ?string => array_key_first(self::scopeOptions()) !== null ? (string) array_key_first(self::scopeOptions()) : null),
            TextInput::make('question_lv')->label(__('comms.form.question_lv'))->required()->maxLength(200),
            TextInput::make('question_ru')->label(__('comms.form.question_ru'))->required()->maxLength(200),
            Textarea::make('body_lv')->label(__('comms.form.details_lv'))->rows(3)->maxLength(2000),
            Textarea::make('body_ru')->label(__('comms.form.details_ru'))->rows(3)->maxLength(2000),
            Repeater::make('options')->label(__('comms.form.options'))
                ->schema([
                    TextInput::make('lv')->label('LV')->required()->maxLength(120),
                    TextInput::make('ru')->label('RU')->required()->maxLength(120),
                ])
                ->columns(2)->minItems(2)->maxItems(8)->defaultItems(2)->reorderable(false)
                ->helperText(__('comms.form.options_help')),
            DateTimePicker::make('opens_at')->label(__('comms.form.opens_at'))->seconds(false)->helperText(__('comms.form.opens_now')),
            DateTimePicker::make('closes_at')->label(__('comms.form.closes_at'))->required()->seconds(false),
            Toggle::make('push')->label(__('comms.form.push'))
                ->helperText($pushAvailable ? __('comms.form.push_help') : __('comms.form.push_off'))
                ->disabled(! $pushAvailable),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{section_id: int|null, question_lv: string, question_ru: string, body_lv: string|null, body_ru: string|null, opens_at: string|null, closes_at: string, options: list<array{lv: string, ru: string}>, push: bool}
     */
    private static function payload(array $data): array
    {
        return [
            'section_id' => self::sectionFromForm($data['section'] ?? null),
            'question_lv' => (string) ($data['question_lv'] ?? ''),
            'question_ru' => (string) ($data['question_ru'] ?? ''),
            'body_lv' => isset($data['body_lv']) ? (string) $data['body_lv'] : null,
            'body_ru' => isset($data['body_ru']) ? (string) $data['body_ru'] : null,
            'opens_at' => isset($data['opens_at']) && $data['opens_at'] !== '' ? (string) $data['opens_at'] : null,
            'closes_at' => (string) ($data['closes_at'] ?? ''),
            'options' => array_values(array_map(static fn ($o): array => ['lv' => (string) ($o['lv'] ?? ''), 'ru' => (string) ($o['ru'] ?? '')], (array) ($data['options'] ?? []))),
            'push' => (bool) ($data['push'] ?? false),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPolls::route('/'),
        ];
    }
}
