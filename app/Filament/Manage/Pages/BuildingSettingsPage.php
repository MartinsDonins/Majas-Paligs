<?php

declare(strict_types=1);

namespace App\Filament\Manage\Pages;

use App\Audit\AuditLogger;
use App\Gdpr\CoreGate;
use App\Gdpr\CoreGateMonitor;
use App\Gdpr\CoreGateStatus;
use App\Gdpr\ParkingGate;
use App\Gdpr\ParkingGateMonitor;
use App\Gdpr\ParkingGateStatus;
use App\Gdpr\RosterGate;
use App\Gdpr\RosterGateMonitor;
use App\Models\Building;
use App\Support\BuildingSettings;
use App\Tenancy\CurrentBuilding;
use BackedEnum;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * Building settings (building_admin + step-up): modules, enforcement mode, manager-sharing flags, manager contact,
 * locale — with the gate status L-core / L1 / L2 and its missing conditions. Round 2 (ROUND2-SPEC §1.2): the house
 * controller, DPIA date and mandate are written ONLY by the opening wizard (one writer per gate input) and are shown
 * here read-only with a link "Mainīt atvēršanas vednī". The DPA fields (date, ref,
 * scope) are READ-ONLY here: CoreDigify is the processor and party to the Art. 28 DPA, so only the platform panel
 * (platform_admin + TOTP, PlatformBuildingContext, platform-chain audit) records them (review fix).
 * Every save is audited; gate transitions alert and audit (CoreGateMonitor).
 *
 * @property-read Schema $form
 */
final class BuildingSettingsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 80;

    protected static ?string $slug = 'settings';

    protected string $view = 'filament.manage.pages.building-settings';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function getNavigationGroup(): string
    {
        return __('admin.nav.governance');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.settings.title');
    }

    public function getTitle(): string
    {
        return __('admin.settings.title');
    }

    public static function canAccess(): bool
    {
        $building = CurrentBuilding::find();

        return $building !== null && Gate::allows('update', $building);
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        $b = CurrentBuilding::get();
        $s = $b->settings;

        $this->form->fill([
            'controller_name' => $s->controller['name'],
            'controller_contact' => $s->controller['contact'],
            'controller_basis_ref' => $s->controller['basis_ref'],
            'dpa_signed_at' => $s->dpaSignedAt,
            'dpa_ref' => $s->dpaRef,
            'dpa_scope' => $s->dpaScope,
            'dpia_completed_at' => $s->dpiaCompletedAt,
            'mandate_ref' => $s->mandateRef,
            'module_heating' => $s->modules['heating'],
            'module_outages' => $s->modules['outages'],
            'module_parking' => $s->modules['parking'],
            'module_announcements' => $s->modules['announcements'],
            'module_calendar' => $s->modules['calendar'],
            'module_polls' => $s->modules['polls'],
            'module_push' => $s->modules['push'],
            'module_requests' => $s->modules['requests'],
            'module_stairwell_log' => $s->modules['stairwell_log'],
            'module_water' => $s->modules['water'],
            'parking_enforcement_mode' => $s->parkingEnforcementMode,
            'parking_rules_adopted_at' => $s->parkingRulesAdoptedAt,
            'parking_amnesty_until' => $s->parkingAmnestyUntil,
            'feature_owner_notice' => $s->parkingFeatures['owner_notice'],
            'feature_problem_reports' => $s->parkingFeatures['problem_reports'],
            'feature_guest_passes' => $s->parkingFeatures['guest_passes'],
            'limit_guest_pass_month' => $s->parkingLimits['guest_pass_month'],
            'limit_guest_pass_active' => $s->parkingLimits['guest_pass_active'],
            'limit_main_per_apartment' => $s->parkingLimits['main_per_apartment'],
            'share_heating_floors' => $s->shareWithManager['heating_floors'],
            'share_apartment_numbers' => $s->shareWithManager['apartment_numbers'],
            'share_decided_ref' => $s->shareWithManager['decided_ref'],
            'manager_name' => $b->manager_name,
            'manager_emergency_phone' => $b->manager_emergency_phone,
            'default_locale' => $b->default_locale,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                // Gate inputs have ONE writer — the opening wizard (ROUND2-SPEC §1.2): read-only here.
                Section::make(__('admin.settings.controller'))
                    ->description(fn (): HtmlString => $this->wizardLink('controller'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('controller_name')->label(__('admin.settings.controller_name'))->disabled()->dehydrated(false),
                        TextInput::make('controller_contact')->label(__('admin.settings.controller_contact'))->disabled()->dehydrated(false),
                        TextInput::make('controller_basis_ref')->label(__('admin.settings.controller_basis'))->disabled()->dehydrated(false),
                    ]),
                Section::make(__('admin.settings.dpa'))
                    ->description(__('admin.settings.dpa_platform_only'))
                    ->columns(2)
                    ->schema([
                        DatePicker::make('dpa_signed_at')->label(__('admin.settings.dpa_signed_at'))->native(false)->displayFormat('d.m.Y')
                            ->disabled()->dehydrated(false),
                        TextInput::make('dpa_ref')->label(__('admin.settings.dpa_ref'))->disabled()->dehydrated(false),
                        CheckboxList::make('dpa_scope')->label(__('admin.settings.dpa_scope'))
                            ->options(collect(BuildingSettings::DPA_SCOPES)->mapWithKeys(fn ($m) => [$m => __('enum.module.'.$m)])->all())
                            ->columns(4)->disabled()->dehydrated(false),
                        DatePicker::make('dpia_completed_at')->label(__('admin.settings.dpia'))->native(false)->displayFormat('d.m.Y')
                            ->disabled()->dehydrated(false)->helperText(fn (): HtmlString => $this->wizardLink('dpia')),
                        TextInput::make('mandate_ref')->label(__('admin.settings.mandate'))->disabled()->dehydrated(false)
                            ->helperText(fn (): HtmlString => $this->wizardLink('mandate')),
                    ]),
                Section::make(__('admin.settings.modules'))
                    ->columns(2)
                    ->schema([
                        Toggle::make('module_heating')->label(__('enum.module.heating')),
                        Toggle::make('module_outages')->label(__('enum.module.outages')),
                        Toggle::make('module_parking')->label(__('enum.module.parking'))
                            ->helperText(__('admin.settings.parking_module_help')),
                        // Round 5 modules (house.json): what residents get, who sees what (LV/RU explanation).
                        Toggle::make('module_requests')->label(__('enum.module.requests'))
                            ->helperText(__('house.settings.requests_help')),
                        Toggle::make('module_stairwell_log')->label(__('enum.module.stairwell_log'))
                            ->helperText(__('house.settings.stairwell_log_help')),
                        Toggle::make('module_water')->label(__('enum.module.water'))
                            ->helperText(__('house.settings.water_help')),
                    ]),
                // Round 5 — communication (Ziņas): every module explained in LV / RU; all default OFF.
                Section::make(__('comms.settings.title'))
                    ->description(__('comms.settings.help'))
                    ->columns(2)
                    ->schema([
                        Toggle::make('module_announcements')->label(__('enum.module.announcements'))
                            ->helperText(__('comms.settings.announcements_help')),
                        Toggle::make('module_calendar')->label(__('enum.module.calendar'))
                            ->helperText(__('comms.settings.calendar_help')),
                        Toggle::make('module_polls')->label(__('enum.module.polls'))
                            ->helperText(__('comms.settings.polls_help')),
                        Toggle::make('module_push')->label(__('enum.module.push'))
                            ->helperText(__('comms.settings.push_help')),
                    ]),
                Section::make(__('admin.settings.parking'))
                    ->description(__('admin.settings.parking_help'))
                    ->columns(3)
                    ->schema([
                        Select::make('parking_enforcement_mode')->label(__('admin.settings.enforcement_mode'))
                            ->options(collect(BuildingSettings::ENFORCEMENT_MODES)->mapWithKeys(fn ($m) => [$m => __('admin.settings.enforcement.'.$m)])->all())
                            ->required(),
                        DatePicker::make('parking_rules_adopted_at')->label(__('admin.settings.rules_adopted'))->native(false)->displayFormat('d.m.Y'),
                        DatePicker::make('parking_amnesty_until')->label(__('admin.settings.amnesty_until'))->native(false)->displayFormat('d.m.Y'),
                    ]),
                // Round 5 (PARK-020…023): optional neighbour tools, each OFF by default. Residents reach them only
                // with the parking module on (gate L2); changing them needs building_admin + fresh step-up.
                Section::make(__('neighbours.settings.title'))
                    ->description(__('neighbours.settings.help'))
                    ->columns(3)
                    ->schema([
                        Toggle::make('feature_owner_notice')->label(__('neighbours.settings.owner_notice'))
                            ->helperText(__('neighbours.settings.owner_notice_help')),
                        Toggle::make('feature_problem_reports')->label(__('neighbours.settings.problem_reports'))
                            ->helperText(__('neighbours.settings.problem_reports_help')),
                        Toggle::make('feature_guest_passes')->label(__('neighbours.settings.guest_passes'))
                            ->helperText(__('neighbours.settings.guest_passes_help')),
                        TextInput::make('limit_guest_pass_month')->label(__('neighbours.settings.limit_month'))
                            ->numeric()->integer()->minValue(0)->maxValue(100)->required(),
                        TextInput::make('limit_guest_pass_active')->label(__('neighbours.settings.limit_active'))
                            ->numeric()->integer()->minValue(1)->maxValue(100)->required(),
                        TextInput::make('limit_main_per_apartment')->label(__('neighbours.settings.limit_main'))
                            ->helperText(__('neighbours.settings.limit_main_help'))
                            ->numeric()->integer()->minValue(1)->maxValue(100)->required(),
                    ]),
                Section::make(__('admin.settings.sharing'))
                    ->description(__('admin.settings.sharing_help'))
                    ->columns(2)
                    ->schema([
                        Toggle::make('share_heating_floors')->label(__('admin.settings.share_floors'))->live(),
                        Toggle::make('share_apartment_numbers')->label(__('admin.settings.share_numbers'))
                            ->disabled(fn (Get $get): bool => ! $get('share_heating_floors')),
                        TextInput::make('share_decided_ref')->label(__('admin.settings.share_ref'))->maxLength(200),
                    ]),
                Section::make(__('admin.settings.manager'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('manager_name')->label(__('admin.settings.manager_name'))->maxLength(200),
                        TextInput::make('manager_emergency_phone')->label(__('admin.settings.manager_phone'))
                            ->helperText(__('admin.settings.manager_phone_help'))
                            ->regex('/^[0-9+ ()\-]{5,20}$/')->maxLength(20),
                        Select::make('default_locale')->label(__('admin.settings.default_locale'))
                            ->options(['lv' => 'Latviešu', 'ru' => 'Русский'])->required(),
                    ]),
            ]);
    }

    public function save(): void
    {
        $building = CurrentBuilding::get();
        Gate::authorize('update', $building);

        $data = $this->form->getState();
        $before = CoreGate::status($building);
        $parkingBefore = ParkingGate::status($building);
        $rosterBefore = RosterGate::status($building);

        try {
            $settings = $building->settings->with([
                'modules' => [
                    'heating' => (bool) ($data['module_heating'] ?? false),
                    'outages' => (bool) ($data['module_outages'] ?? false),
                    'parking' => (bool) ($data['module_parking'] ?? $building->settings->modules['parking']),
                    'announcements' => (bool) ($data['module_announcements'] ?? false),
                    'calendar' => (bool) ($data['module_calendar'] ?? false),
                    'polls' => (bool) ($data['module_polls'] ?? false),
                    'push' => (bool) ($data['module_push'] ?? false),
                    'requests' => (bool) ($data['module_requests'] ?? false),
                    'stairwell_log' => (bool) ($data['module_stairwell_log'] ?? false),
                    'water' => (bool) ($data['module_water'] ?? false),
                ],
                'parking_enforcement_mode' => $data['parking_enforcement_mode'] ?? 'visible_permit',
                'parking_rules_adopted_at' => $data['parking_rules_adopted_at'] ?? null,
                'parking_amnesty_until' => $data['parking_amnesty_until'] ?? null,
                'parking_features' => [
                    'owner_notice' => (bool) ($data['feature_owner_notice'] ?? false),
                    'problem_reports' => (bool) ($data['feature_problem_reports'] ?? false),
                    'guest_passes' => (bool) ($data['feature_guest_passes'] ?? false),
                ],
                'parking_limits' => [
                    'guest_pass_month' => (int) ($data['limit_guest_pass_month'] ?? $building->settings->parkingLimits['guest_pass_month']),
                    'guest_pass_active' => (int) ($data['limit_guest_pass_active'] ?? $building->settings->parkingLimits['guest_pass_active']),
                    'main_per_apartment' => (int) ($data['limit_main_per_apartment'] ?? $building->settings->parkingLimits['main_per_apartment']),
                ],
                'share_with_manager' => [
                    'heating_floors' => (bool) ($data['share_heating_floors'] ?? false),
                    'apartment_numbers' => (bool) ($data['share_heating_floors'] ?? false) && (bool) ($data['share_apartment_numbers'] ?? false),
                    'decided_ref' => $data['share_decided_ref'] ?? null,
                ],
            ]);
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        $oldSettings = $building->settings->toArray();

        // Manager-sharing flags (heating floors / apartment numbers): building_admin + fresh step-up, own audit row.
        $sharingChanged = $settings->shareWithManager !== $building->settings->shareWithManager;
        if ($sharingChanged && ! Gate::allows('updateSharing', $building)) {
            Notification::make()->danger()->title(__('admin.settings.sharing_step_up'))->send();

            return;
        }

        // Parking gate fields (DPA scope, DPIA, mandate, module, rules, mode): building_admin + fresh step-up (C.0).
        $old = $building->settings;
        $parkingChanged = $settings->modules['parking'] !== $old->modules['parking']
            || in_array('parking', $settings->dpaScope, true) !== in_array('parking', $old->dpaScope, true)
            || $settings->dpiaCompletedAt !== $old->dpiaCompletedAt
            || $settings->mandateRef !== $old->mandateRef
            || $settings->parkingEnforcementMode !== $old->parkingEnforcementMode
            || $settings->parkingRulesAdoptedAt !== $old->parkingRulesAdoptedAt
            || $settings->parkingFeatures !== $old->parkingFeatures
            || $settings->parkingLimits !== $old->parkingLimits;
        if ($parkingChanged && ! Gate::allows('updateParkingGate', $building)) {
            Notification::make()->danger()->title(__('admin.settings.sharing_step_up'))->send();

            return;
        }

        // The resident module can be switched ON only at L2 (and is switched off automatically when L2 is lost).
        if ($settings->modules['parking'] && ! $old->modules['parking'] && ! $this->wouldReachL2($building, $settings)) {
            Notification::make()->danger()->title(__('admin.settings.parking_needs_l2'))->send();

            return;
        }

        $building->forceFill([
            'settings' => $settings,
            'manager_name' => $data['manager_name'] ?? null,
            'manager_emergency_phone' => $data['manager_emergency_phone'] ?? null,
            'default_locale' => $data['default_locale'] ?? 'lv',
        ])->save();

        $changed = array_keys(array_filter(
            $settings->toArray(),
            fn ($value, $key) => ($oldSettings[$key] ?? null) !== $value,
            ARRAY_FILTER_USE_BOTH,
        ));
        AuditLogger::record('settings.update', $building, data: ['changed' => $changed]);

        if ($sharingChanged) {
            AuditLogger::record('settings.sharing', $building, reasonText: $settings->shareWithManager['decided_ref'], data: [
                'heating_floors' => $settings->shareWithManager['heating_floors'],
                'apartment_numbers' => $settings->shareWithManager['apartment_numbers'],
            ]);
        }

        CoreGateMonitor::afterChange($building, $before);
        ParkingGateMonitor::afterChange($building, $parkingBefore);
        RosterGateMonitor::afterChange($building, $rosterBefore);

        Notification::make()->success()->title(__('admin.settings.saved'))->send();
    }

    /**
     * "Mainīt atvēršanas vednī" → opening#step-<step>.
     */
    public function wizardLink(string $step): HtmlString
    {
        $url = HouseOpeningWizardPage::getUrl(tenant: CurrentBuilding::get()).'#step-'.$step;

        return new HtmlString('<a href="'.e($url).'" class="text-primary-600 underline">'.e(__('opening.settings_link')).'</a>');
    }

    public function gateStatus(): CoreGateStatus
    {
        return CoreGate::status(CurrentBuilding::get());
    }

    public function parkingGate(): ParkingGateStatus
    {
        return ParkingGate::status(CurrentBuilding::get());
    }

    /**
     * Gate L2 with the NEW settings applied (the same save may complete the last condition and enable the module).
     */
    private function wouldReachL2(Building $building, BuildingSettings $settings): bool
    {
        $original = $building->settings;
        $building->setAttribute('settings', $settings);

        try {
            return ParkingGate::status($building)->l2();
        } finally {
            $building->setAttribute('settings', $original);
        }
    }

    public function building(): Building
    {
        return CurrentBuilding::get();
    }
}
