<?php

declare(strict_types=1);

namespace App\Filament\Manage\Pages;

use App\Enums\PermitType;
use App\Filament\Manage\Resources\PermitResource;
use App\Gdpr\ParkingGate;
use App\Models\Apartment;
use App\Models\Permit;
use App\Models\User;
use App\Services\Parking\ParkingActionFailed;
use App\Services\Parking\PermitQuickEntryService;
use App\Tenancy\CurrentBuilding;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * "Caurlaides — ātrā ievade" (R4, owner request 2026-12-09: "lai var ievadīt caurlaides nr., mašīnas nr."). One screen
 * for parking_officer / building_admin to type a stack of paper permits: number, type (pastāvīgā / viesa), apartment,
 * 1–3 plates, valid until. Enter saves (PermitQuickEntryService, one transaction) and clears the permit-specific
 * fields for the next one — type and end date stay, focus returns to the number. Warnings appear while typing
 * (codes only: number already active here / elsewhere, plate registered in another apartment, …).
 *
 * Gate: like every parking staff screen it needs L1 (policy + model guards). Below L1 the page is not in the menu,
 * and opened by URL it shows only the explanation card with the missing conditions and the wizard link.
 *
 * @property-read Schema $form
 */
final class PermitQuickEntryPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static ?int $navigationSort = 51;

    protected static ?string $slug = 'permits-quick';

    protected string $view = 'filament.manage.pages.permit-quick-entry';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** Last saved permit (number + apartment) for the confirmation line — never a plate. */
    public ?string $lastSaved = null;

    public int $savedCount = 0;

    public static function getNavigationGroup(): string
    {
        return __('admin.nav.parking');
    }

    public static function getNavigationLabel(): string
    {
        return __('parking.quick.nav');
    }

    public function getTitle(): string
    {
        return __('parking.quick.title');
    }

    public static function canAccess(): bool
    {
        // Parking staff at any level (below L1 the page explains what is missing); saving needs PermitPolicy::create.
        return ParkingStatusPage::canAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (ParkingGate::current()?->l1() ?? false) && self::canAccess();
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->form->fill(['type' => PermitType::Main->value, 'valid_to' => self::defaultValidTo()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Grid::make(['default' => 1, 'sm' => 2, 'xl' => 4])->schema([
                    TextInput::make('number')->label(__('parking.quick.number'))
                        ->required()->maxLength(32)->autofocus()->autocomplete('off')
                        ->extraInputAttributes(['data-testid' => 'quick-number', 'spellcheck' => 'false', 'autocapitalize' => 'characters', 'class' => 'font-mono'])
                        ->live(onBlur: true),
                    ToggleButtons::make('type')->label(__('parking.quick.type'))
                        ->options([PermitType::Main->value => __('parking.quick.type_main'), PermitType::Guest->value => __('parking.quick.type_guest')])
                        ->icons([PermitType::Main->value => Heroicon::OutlinedHome, PermitType::Guest->value => Heroicon::OutlinedUserGroup])
                        ->inline()->required()->live(),
                    TextInput::make('apartment')->label(__('parking.quick.apartment'))
                        ->required()->numeric()->minValue(1)->maxValue(9999)->inputMode('numeric')->autocomplete('off')
                        ->extraInputAttributes(['data-testid' => 'quick-apartment'])
                        ->live(onBlur: true),
                    DatePicker::make('valid_to')->label(__('parking.quick.valid_to'))
                        ->native()->helperText(__('parking.quick.valid_to_help')),
                ]),
                Grid::make(['default' => 1, 'sm' => 3])->schema([
                    TextInput::make('plate_1')->label(fn (Get $get): string => $get('type') === PermitType::Guest->value ? __('parking.quick.plate_guest') : __('parking.quick.plate_main'))
                        ->required(fn (Get $get): bool => $get('type') === PermitType::Main->value)
                        ->maxLength(16)->autocomplete('off')
                        ->extraInputAttributes(['data-testid' => 'quick-plate-1', 'spellcheck' => 'false', 'autocapitalize' => 'characters', 'class' => 'font-mono uppercase tracking-wider'])
                        ->live(onBlur: true),
                    TextInput::make('plate_2')->label(__('parking.quick.plate_more', ['n' => 2]))->maxLength(16)->autocomplete('off')
                        ->extraInputAttributes(['data-testid' => 'quick-plate-2', 'spellcheck' => 'false', 'autocapitalize' => 'characters', 'class' => 'font-mono uppercase tracking-wider'])
                        ->live(onBlur: true),
                    TextInput::make('plate_3')->label(__('parking.quick.plate_more', ['n' => 3]))->maxLength(16)->autocomplete('off')
                        ->extraInputAttributes(['data-testid' => 'quick-plate-3', 'spellcheck' => 'false', 'autocapitalize' => 'characters', 'class' => 'font-mono uppercase tracking-wider'])
                        ->live(onBlur: true),
                ]),
            ]);
    }

    /**
     * Enter / "Saglabāt un nākamā".
     */
    public function save(): void
    {
        Gate::authorize('create', Permit::class);
        $data = $this->form->getState();
        $apartment = $this->apartment($data['apartment'] ?? null);

        if ($apartment === null) {
            $this->addError('data.apartment', __('parking.quick.error.apartment'));

            return;
        }

        try {
            $result = app(PermitQuickEntryService::class)->save(
                $this->actor(),
                $apartment,
                (string) ($data['number'] ?? ''),
                PermitType::from((string) ($data['type'] ?? PermitType::Main->value)),
                [(string) ($data['plate_1'] ?? ''), (string) ($data['plate_2'] ?? ''), (string) ($data['plate_3'] ?? '')],
                filled($data['valid_to'] ?? null) ? CarbonImmutable::parse((string) $data['valid_to'], 'Europe/Riga') : null,
            );
        } catch (ParkingActionFailed $e) {
            Notification::make()->danger()->title($e->label())->send();

            return;
        }

        $this->savedCount++;
        $this->lastSaved = __('parking.quick.saved', ['number' => $result['permit']->number, 'apartment' => $apartment->number]);
        Notification::make()->success()->title($this->lastSaved)->send();

        // Ready for the next paper permit: keep type and end date, clear the rest, focus the number.
        $this->form->fill(['type' => $data['type'] ?? PermitType::Main->value, 'valid_to' => $data['valid_to'] ?? null]);
        $this->dispatch('quick-entry-saved');
    }

    /**
     * Live warnings for the current form state (codes → LV / RU text). Never a plate or another apartment's number.
     *
     * @return array{errors: list<string>, notes: list<string>}
     */
    public function warnings(): array
    {
        if (! (ParkingGate::current()?->l1() ?? false)) {
            return ['errors' => [], 'notes' => []];
        }

        $data = $this->data ?? [];
        $apartmentInput = $data['apartment'] ?? null;
        $apartment = $this->apartment($apartmentInput);
        $plates = array_values(array_filter([(string) ($data['plate_1'] ?? ''), (string) ($data['plate_2'] ?? ''), (string) ($data['plate_3'] ?? '')], static fn (string $p): bool => trim($p) !== ''));
        $type = PermitType::tryFrom((string) ($data['type'] ?? '')) ?? PermitType::Main;

        $out = app(PermitQuickEntryService::class)->check($apartment, (string) ($data['number'] ?? ''), $type, $plates);
        if (filled($apartmentInput) && $apartment === null) {
            $out['errors'][] = 'apartment';
        }

        return $out;
    }

    /**
     * Missing conditions of gate L1 (null = open) for the explanation card.
     *
     * @return list<string>|null
     */
    public function gateMissing(): ?array
    {
        $status = ParkingGate::current();

        return $status !== null && $status->l1() ? null : ($status?->missingLabels(1) ?? []);
    }

    public function wizardUrl(): string
    {
        return HouseOpeningWizardPage::getUrl(tenant: CurrentBuilding::get());
    }

    public function permitsUrl(): string
    {
        return PermitResource::getUrl(tenant: CurrentBuilding::get());
    }

    private function apartment(mixed $number): ?Apartment
    {
        if (! is_numeric($number)) {
            return null;
        }

        return Apartment::query()->active()->where('number', (int) $number)->first();
    }

    private function actor(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    /**
     * Paper permits usually run to the end of the year; in the last two months of a year the new ones are for the
     * next year (a different date is one tap in the picker).
     */
    public static function defaultValidTo(?CarbonImmutable $today = null): string
    {
        $today ??= CarbonImmutable::now('Europe/Riga');

        return ($today->month >= 11 ? $today->addYear() : $today)->endOfYear()->toDateString();
    }
}
