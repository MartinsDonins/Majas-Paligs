<?php

declare(strict_types=1);

use Database\Support\Pg;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R4 parking (owner request 2026-12-09):
 *
 * - Residents report "this car stands with guest permit Nr. …" (tab "Viesa caurlaide" of "Atrodi caurlaidi"):
 *   permit_plate_observations.source gains `resident`; plate_lookups.reason_code gains `guest_report` (every report
 *   consumes the shared lookup quota and writes one log row, result always NULL — no registration oracle).
 * - One resident row per guest permit + plate + day + reporter (partial UNIQUE): a repeated report the same day is a
 *   no-op, so one neighbour cannot inflate the "bieži ar viesa caurlaidi" day count.
 * - The resident lookup quota default moves from 5/h, 20/day, 200/day per building to 15/h, 60/day, 400/day
 *   (docs/SECURITY.md). BuildingSettings::toArray() stores the quota in every saved settings document, so a new DTO
 *   default alone would never reach an existing house: houses still on the untouched old default are moved too
 *   (a house that customised its quota keeps it).
 */
return new class extends Migration
{
    private const OLD_QUOTA = ['user_hour' => 5, 'user_day' => 20, 'building_day' => 200];

    private const NEW_QUOTA = ['user_hour' => 15, 'user_day' => 60, 'building_day' => 400];

    public function up(): void
    {
        DB::statement('ALTER TABLE permit_plate_observations DROP CONSTRAINT IF EXISTS permit_plate_observations_source_check');
        Pg::enumCheck('permit_plate_observations', 'source', ['import', 'officer', 'resident']);
        DB::statement("CREATE UNIQUE INDEX permit_plate_observations_resident_daily_uq ON permit_plate_observations
            (building_id, permit_id, plate_bidx, observed_on, created_by) WHERE source = 'resident'");

        DB::statement('ALTER TABLE plate_lookups DROP CONSTRAINT IF EXISTS plate_lookups_reason_code_check');
        Pg::enumCheck('plate_lookups', 'reason_code', ['blocking', 'unknown_car', 'own_check', 'other', 'declaration', 'sighting', 'guest_report']);

        $this->moveQuota(self::OLD_QUOTA, self::NEW_QUOTA);
    }

    public function down(): void
    {
        $this->moveQuota(self::NEW_QUOTA, self::OLD_QUOTA);

        DB::statement('DROP INDEX IF EXISTS permit_plate_observations_resident_daily_uq');
        DB::statement("DELETE FROM permit_plate_observations WHERE source = 'resident'");
        DB::statement('ALTER TABLE permit_plate_observations DROP CONSTRAINT IF EXISTS permit_plate_observations_source_check');
        Pg::enumCheck('permit_plate_observations', 'source', ['import', 'officer']);
        // plate_lookups is append-only (no DELETE for the owner either): keep the wider CHECK on the way down.
    }

    /**
     * @param  array<string, int>  $from
     * @param  array<string, int>  $to
     */
    private function moveQuota(array $from, array $to): void
    {
        DB::statement(
            "UPDATE buildings SET settings = jsonb_set(settings::jsonb, '{lookup_quota}', ?::jsonb)
              WHERE settings::jsonb -> 'lookup_quota' = ?::jsonb",
            [json_encode($to, JSON_THROW_ON_ERROR), json_encode($from, JSON_THROW_ON_ERROR)],
        );
    }
};
