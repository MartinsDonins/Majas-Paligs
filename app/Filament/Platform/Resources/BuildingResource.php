<?php

declare(strict_types=1);

namespace App\Filament\Platform\Resources;

use App\Auth\StepUpService;
use App\Enums\BuildingRoleType;
use App\Enums\BuildingStatus;
use App\Enums\Locale;
use App\Filament\Platform\Pages\BuildingGeneratorPage;
use App\Filament\Platform\Resources\BuildingResource\Pages;
use App\Models\Building;
use App\Models\BuildingSeries;
use App\Models\User;
use App\Platform\PlatformBuildingContext;
use App\Platform\PlatformPurpose;
use App\Services\Documents\DocumentService;
use App\Services\Memberships\BuildingRoleService;
use App\Services\Team\TeamInvitationRefused;
use App\Services\Team\TeamInvitationService;
use App\Support\BuildingSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Livewire\Component;

/**
 * Buildings (non-tenant columns only). Structure is created by the generator; the first building_admin is
 * bootstrapped here and the Art. 28 DPA (date, ref, scope) is recorded here — all inside PlatformBuildingContext
 * (platform_admin + fresh TOTP, audited platform-chain entry). The house's own manage panel shows the DPA read-only.
 */
final class BuildingResource extends Resource
{
    protected static ?string $model = Building::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationGroup(): string
    {
        return __('admin.nav.buildings');
    }

    public static function getModelLabel(): string
    {
        return __('admin.building.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.building.plural');
    }

    public static function canViewAny(): bool
    {
        return auth()->user() instanceof User && auth()->user()->isPlatformAdmin();
    }

    public static function canCreate(): bool
    {
        return self::canViewAny();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canViewAny();
    }

    /**
     * Filament ≥ 5.12.1 checks the model policy BEFORE a `canEdit()` override (an override may only deny). BuildingPolicy
     * ::update is the building panel's rule (building_admin inside the house's tenant context); this platform resource
     * edits the house record outside any tenant context, so it answers for itself: platform_admin only (the panel also
     * requires MFA, PlatformPanelProvider).
     */
    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return self::canViewAny() ? Response::allow() : Response::deny();
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->schema([
                TextInput::make('name')->label(__('admin.building.name'))->required()->maxLength(200),
                TextInput::make('slug')->label(__('admin.building.slug'))->required()->maxLength(64)
                    ->regex('/^[a-z0-9]+(-[a-z0-9]+)*$/')->unique(ignoreRecord: true),
                TextInput::make('address_line')->label(__('admin.building.address'))->required()->maxLength(200),
                TextInput::make('city')->label(__('admin.building.city'))->required()->maxLength(100),
                TextInput::make('postcode')->label(__('admin.building.postcode'))->maxLength(10),
                TextInput::make('address_code')->label(__('admin.building.address_code'))->maxLength(20),
                TextInput::make('cadastre_designation')->label(__('admin.building.cadastre'))->maxLength(20),
                Select::make('series_id')->label(__('admin.series.label'))->options(fn () => BuildingSeries::query()->pluck('code', 'id')->all()),
                TextInput::make('floors')->label(__('admin.section.floors'))->numeric()->required()->minValue(1)->maxValue(30),
                TextInput::make('year_built')->label(__('admin.building.year'))->numeric(),
                TextInput::make('manager_name')->label(__('admin.settings.manager_name'))->maxLength(200),
                Select::make('status')->label(__('admin.building.status'))->options(BuildingStatus::options())->required(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('admin.building.name'))->searchable()->sortable(),
                TextColumn::make('slug')->label(__('admin.building.slug')),
                TextColumn::make('city')->label(__('admin.building.city')),
                TextColumn::make('series.code')->label(__('admin.series.label')),
                TextColumn::make('status')->label(__('admin.building.status'))->formatStateUsing(fn (BuildingStatus $state) => $state->label())->badge(),
            ])
            ->recordActions([
                // FIRSTRUN-001: the house's opening status + "Kļūt par administratoru" / "Piesaistīt mani dzīvoklim".
                Action::make('overview')
                    ->label(__('start.house.overview'))
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (Building $record): string => route('admin.house', ['building' => $record->slug])),
                EditAction::make(),
                ActionGroup::make([
                    Action::make('generate')
                        ->label(__('admin.generator.open'))
                        ->icon(Heroicon::OutlinedSparkles)
                        ->url(fn (Building $record): string => BuildingGeneratorPage::getUrl(['building' => $record->id])),
                    Action::make('dpa')
                        ->label(__('admin.building.dpa_record'))
                        ->icon(Heroicon::OutlinedDocumentCheck)
                        ->fillForm(fn (Building $record): array => [
                            'dpa_signed_at' => $record->settings->dpaSignedAt,
                            'dpa_ref' => $record->settings->dpaRef,
                            'dpa_scope' => $record->settings->dpaScope,
                        ])
                        ->schema([
                            DatePicker::make('dpa_signed_at')->label(__('admin.settings.dpa_signed_at'))->native(false)->displayFormat('d.m.Y'),
                            TextInput::make('dpa_ref')->label(__('admin.settings.dpa_ref'))->maxLength(120),
                            CheckboxList::make('dpa_scope')->label(__('admin.settings.dpa_scope'))
                                ->options(collect(BuildingSettings::DPA_SCOPES)->mapWithKeys(fn ($m) => [$m => __('enum.module.'.$m)])->all())
                                ->columns(4),
                        ])
                        ->requiresConfirmation()
                        ->modalDescription(__('admin.building.dpa_record_help'))
                        ->action(function (Building $record, array $data): void {
                            self::recordDpa($record, $data);
                            Notification::make()->success()->title(__('admin.settings.saved'))->send();
                        }),
                    Action::make('bootstrapAdmin')
                        ->label(__('admin.building.bootstrap_admin'))
                        ->icon(Heroicon::OutlinedKey)
                        ->schema([
                            TextInput::make('email')->label(__('auth.email.label'))->email()->required()->maxLength(254),
                            TextInput::make('mandate_ref')->label(__('admin.role.mandate'))->maxLength(200),
                        ])
                        ->requiresConfirmation()
                        ->action(function (Building $record, array $data, Component $livewire): void {
                            /** @var User $actor */
                            $actor = auth()->user();

                            // Granting a role to someone else: one passkey tap / TOTP code of this session (ADR 0006).
                            if (! app(StepUpService::class)->demandStrong($actor, $livewire)) {
                                return;
                            }

                            $email = mb_strtolower(trim((string) $data['email']));
                            $user = User::query()->where('email', $email)->whereNull('anonymised_at')->first()
                                ?? User::query()->create(['email' => $email]);

                            PlatformBuildingContext::run($record, PlatformPurpose::RoleBootstrap, function () use ($actor, $user, $data): void {
                                app(BuildingRoleService::class)->grant($actor, $user, BuildingRoleType::BuildingAdmin, null, $data['mandate_ref'] ?? null);
                            });

                            Notification::make()->success()->title(__('admin.role.granted'))->send();
                        }),
                    // ROUND2-SPEC §2.4: invite the house's first administrator by e-mail — the owner's account does not
                    // have to exist; it is created only after the invitee confirms the address with a code.
                    Action::make('inviteAdmin')
                        ->label(__('admin.building.invite_admin'))
                        ->icon(Heroicon::OutlinedEnvelope)
                        ->schema([
                            TextInput::make('email')->label(__('auth.email.label'))->email()->required()->maxLength(254),
                            TextInput::make('mandate_ref')->label(__('admin.role.mandate'))->maxLength(200),
                            Select::make('locale')->label(__('admin.team.mail_locale'))->required()->default('lv')
                                ->options(['lv' => 'Latviešu', 'ru' => 'Русский']),
                        ])
                        ->action(function (Building $record, array $data, Component $livewire): void {
                            /** @var User $actor */
                            $actor = auth()->user();

                            if (! app(StepUpService::class)->demandStrong($actor, $livewire)) {
                                return;
                            }

                            $refused = PlatformBuildingContext::run($record, PlatformPurpose::RoleBootstrap, function () use ($actor, $data): ?string {
                                try {
                                    app(TeamInvitationService::class)->invite(
                                        $actor,
                                        (string) $data['email'],
                                        BuildingRoleType::BuildingAdmin,
                                        [],
                                        $data['mandate_ref'] ?? null,
                                        Locale::from((string) ($data['locale'] ?? 'lv')),
                                        platformBootstrap: true,
                                    );
                                } catch (TeamInvitationRefused $e) {
                                    return $e->getMessage();
                                }

                                return null;
                            });

                            $refused === null
                                ? Notification::make()->success()->title(__('admin.team.invited'))->send()
                                : Notification::make()->warning()->title($refused)->send();
                        }),
                ]),
            ]);
    }

    /**
     * Platform-only DPA record: the gates (L-core, parking L1) open on CoreDigify's confirmation, never on the
     * building admin's own say-so. Audited on the building chain (who/what) + the platform chain (context entry).
     *
     * @param  array<string, mixed>  $data
     */
    public static function recordDpa(Building $building, array $data): void
    {
        PlatformBuildingContext::run($building, PlatformPurpose::DpaRecord, function (Building $b) use ($data): void {
            // One writer of the DPA fields (also used by "Atvēršanas pieprasījumi"): audit + all three gate monitors.
            DocumentService::applyDpa(
                $b,
                $data['dpa_signed_at'] ?? null,
                $data['dpa_ref'] ?? null,
                array_values(array_map('strval', (array) ($data['dpa_scope'] ?? []))),
            );
        });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBuildings::route('/'),
            'create' => Pages\CreateBuilding::route('/create'),
            'edit' => Pages\EditBuilding::route('/{record}/edit'),
        ];
    }
}
