<?php

declare(strict_types=1);

use Database\Support\Pg;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Round 5 parking (owner request 2026-12-10: "kaimiņi var sākt lietot un ziņot par problēmām — šodien atkal signalizācija
 * vienam auto skanēja"):
 *
 * - parking_reports: ONE queue for "Paziņot auto īpašniekam" (PARK-020) and resident problem reports (PARK-021). One row
 *   per car (blind index) + category + day in Riga — a repeat the same day is a "+1" (parking_report_reporters, one row
 *   per person). Plate only as PlateVault ciphertext + per-building blind index (re-keyed by plates:rekey). The reporters
 *   are visible to the parking officer / building admin only (audited), never to the car's apartment. Photo on the
 *   private disk (re-encoded, no EXIF), deleted after 90 days; records after 12 months (prune:parking-reports).
 * - guest_passes: the digital guest pass of an apartment for one plate, 2 / 4 / 12 / 24 / 48 h (PARK-022). Sealed plate +
 *   blind index; pruned 90 days after it ended (prune:guest-passes) so the 90-day guest analytics window stays complete.
 * - plate_lookups.reason_code gains owner_notice (the reporter is SHOWN "sent" / "not registered", so it is a lookup with
 *   its result logged) and problem_report (consumes the shared quota like a sighting, result NULL). Issuing a guest pass
 *   is not a lookup: its answer is the same whatever the plate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parking_reports', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('building_id');
            $table->binary('plate_ciphertext');
            $table->binary('plate_bidx');
            $table->smallInteger('plate_key_version');
            $table->text('category');
            $table->date('report_day');
            $table->text('place')->nullable();
            $table->text('note')->nullable();
            $table->text('status')->default('new');
            $table->integer('reports_count')->default(1);
            $table->integer('owner_notices')->default(0);
            $table->timestampTz('last_notified_at')->nullable();
            $table->boolean('registered')->default(false);
            $table->foreignId('reporter_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('photo_path')->nullable();
            $table->integer('photo_bytes')->nullable();
            $table->foreignId('photo_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('photo_deleted_at')->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('handled_at')->nullable();
            $table->timestampsTz();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->unique(['building_id', 'id']);
            $table->unique(['building_id', 'plate_bidx', 'category', 'report_day']);
            $table->index(['building_id', 'status', 'report_day']);
        });
        Pg::enumCheck('parking_reports', 'category', ['alarm', 'lights', 'window', 'blocking', 'damage', 'no_permit', 'disabled_spot', 'other']);
        Pg::enumCheck('parking_reports', 'status', ['new', 'checked', 'warning_placed', 'forwarded', 'rejected']);
        DB::statement('ALTER TABLE parking_reports ADD CONSTRAINT parking_reports_bidx_length_check CHECK (octet_length(plate_bidx) = 32)');
        DB::statement('ALTER TABLE parking_reports ADD CONSTRAINT parking_reports_counts_check CHECK (reports_count >= 1 AND owner_notices >= 0)');
        DB::statement('ALTER TABLE parking_reports ADD CONSTRAINT parking_reports_text_check CHECK ((place IS NULL OR char_length(place) <= 120) AND (note IS NULL OR char_length(note) <= 200))');

        Schema::create('parking_report_reporters', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('building_id');
            $table->ulid('report_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('apartment_id');
            $table->text('via');
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->unique(['building_id', 'id']);
            $table->unique(['report_id', 'user_id']);
            $table->index(['building_id', 'user_id', 'created_at']);
        });
        Pg::enumCheck('parking_report_reporters', 'via', ['report', 'owner_notice']);
        Pg::tenantFk('parking_report_reporters', 'report_id', 'parking_reports', 'CASCADE');
        Pg::tenantFk('parking_report_reporters', 'apartment_id', 'apartments');

        Schema::create('guest_passes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('building_id');
            $table->unsignedBigInteger('apartment_id');
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->binary('plate_ciphertext');
            $table->binary('plate_bidx');
            $table->smallInteger('plate_key_version');
            $table->smallInteger('hours');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->timestampTz('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->unique(['building_id', 'id']);
            $table->index(['building_id', 'plate_bidx']);
            $table->index(['building_id', 'apartment_id', 'starts_at']);
        });
        DB::statement('ALTER TABLE guest_passes ADD CONSTRAINT guest_passes_hours_check CHECK (hours IN (2, 4, 12, 24, 48))');
        DB::statement('ALTER TABLE guest_passes ADD CONSTRAINT guest_passes_window_check CHECK (ends_at > starts_at AND ends_at <= starts_at + interval \'48 hours\')');
        DB::statement('ALTER TABLE guest_passes ADD CONSTRAINT guest_passes_bidx_length_check CHECK (octet_length(plate_bidx) = 32)');
        Pg::tenantFk('guest_passes', 'apartment_id', 'apartments');

        DB::statement('ALTER TABLE plate_lookups DROP CONSTRAINT IF EXISTS plate_lookups_reason_code_check');
        Pg::enumCheck('plate_lookups', 'reason_code', ['blocking', 'unknown_car', 'own_check', 'other', 'declaration', 'sighting', 'guest_report', 'owner_notice', 'problem_report']);

        DB::unprepared(<<<'SQL'
-- prune:parking-reports (photos 90 days, records 12 months; reporters cascade) and prune:guest-passes (90 days after end).
GRANT SELECT, DELETE ON parking_reports TO majas_retention;
GRANT UPDATE (photo_path, photo_deleted_at) ON parking_reports TO majas_retention;
GRANT SELECT, DELETE ON parking_report_reporters TO majas_retention;
GRANT SELECT, DELETE ON guest_passes TO majas_retention;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS parking_report_reporters;
DROP TABLE IF EXISTS parking_reports;
DROP TABLE IF EXISTS guest_passes;
SQL);
        // plate_lookups is append-only (no DELETE for the owner either): keep the wider CHECK on the way down.
    }
};
