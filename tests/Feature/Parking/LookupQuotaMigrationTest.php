<?php

declare(strict_types=1);

use App\Models\Building;
use Illuminate\Support\Facades\DB;

/*
 * R4 migration 2026_12_09_000200: BuildingSettings::toArray() stores lookup_quota in every saved settings document, so
 * the new default (15 / 60 / 400) reaches an existing house only through this data step. Houses still on the untouched
 * old default (5 / 20 / 200) move; a house that chose its own quota keeps it; down() moves them back.
 */
it('moves only houses still on the old default lookup quota', function (): void {
    $old = makeBuilding('quota-old', 1, 1);
    $custom = makeBuilding('quota-custom', 1, 1);
    // Written as an old deployment stored them (keys in another order — jsonb equality ignores it).
    DB::table('buildings')->where('id', $old->id)->update(['settings' => DB::raw("jsonb_set(settings::jsonb, '{lookup_quota}', '{\"user_day\": 20, \"user_hour\": 5, \"building_day\": 200}'::jsonb)")]);
    DB::table('buildings')->where('id', $custom->id)->update(['settings' => DB::raw("jsonb_set(settings::jsonb, '{lookup_quota}', '{\"user_hour\": 8, \"user_day\": 20, \"building_day\": 200}'::jsonb)")]);

    $migration = require database_path('migrations/2026_12_09_000200_resident_guest_reports_and_lookup_quota.php');
    $move = (new ReflectionMethod($migration, 'moveQuota'));

    $move->invoke($migration, ['user_hour' => 5, 'user_day' => 20, 'building_day' => 200], ['user_hour' => 15, 'user_day' => 60, 'building_day' => 400]);

    expect(Building::query()->find($old->id)->settings->lookupQuota)->toBe(['user_hour' => 15, 'user_day' => 60, 'building_day' => 400])
        ->and(Building::query()->find($custom->id)->settings->lookupQuota)->toBe(['user_hour' => 8, 'user_day' => 20, 'building_day' => 200]);

    $move->invoke($migration, ['user_hour' => 15, 'user_day' => 60, 'building_day' => 400], ['user_hour' => 5, 'user_day' => 20, 'building_day' => 200]);
    expect(Building::query()->find($old->id)->settings->lookupQuota)->toBe(['user_hour' => 5, 'user_day' => 20, 'building_day' => 200]);
});

it('defaults a new house to 15 / 60 / 400', function (): void {
    expect(makeBuilding('quota-new', 1, 1)->settings->lookupQuota)->toBe(['user_hour' => 15, 'user_day' => 60, 'building_day' => 400]);
});
