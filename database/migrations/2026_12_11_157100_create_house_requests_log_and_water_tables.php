<?php

declare(strict_types=1);

use Database\Support\Pg;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Round 5 — house requests to the manager (MGR-002), stairwell log (INFO-011) and water-loss tracking (WATER-001).
 *
 * Privacy by construction (PLANNING §5 "no free text visible to other residents", "never build door-code storage"):
 * - `details` is the reporter's private note (reporter + building_admin + elder of the stairwell only); residents see
 *   structured fields, apartment COUNTS and a staff-written `public_note` (LV/RU).
 * - A stairwell-log entry of kind `code_on_wall` can hold neither text nor a photo (CHECK), so a door code can never be
 *   stored; only `found` / `lost` entries may make their photo visible to the stairwell (`photo_public`, CHECK).
 * - "Arī mani skar" counts apartments, not people: UNIQUE(request_id, apartment_id).
 * - A request in status `reported` always carries the manager's ticket number and date (CHECK).
 * Water-loss rows are house aggregates from the manager's bill (no personal data): UNIQUE(building_id, period).
 *
 * Every user FK is nullable + ON DELETE SET NULL (prune:users hard-deletes tombstones later). Retention
 * (prune:house-photos, majas_retention): photos 30 days after closing, stairwell-log entries 12 months after closing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('house_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('building_id');
            $table->unsignedBigInteger('section_id')->nullable();
            $table->text('category');
            $table->text('place')->nullable();
            $table->smallInteger('floor')->nullable();
            $table->text('details')->nullable();
            $table->jsonb('public_note')->nullable();
            $table->text('photo_path')->nullable();
            $table->integer('photo_bytes')->nullable();
            $table->timestampTz('photo_deleted_at')->nullable();
            $table->text('status')->default('new');
            $table->text('manager_ref')->nullable();
            $table->date('reported_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->text('source')->default('resident');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('created_by_apartment_id')->nullable();
            $table->timestampsTz();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->index(['building_id', 'created_at']);
            $table->index(['building_id', 'created_by_user_id']);
            $table->unique(['building_id', 'id']);
        });
        DB::statement("ALTER TABLE house_requests ADD COLUMN is_open boolean GENERATED ALWAYS AS (status IN ('new', 'reported', 'in_progress')) STORED");
        DB::statement('CREATE INDEX house_requests_open_idx ON house_requests (building_id, is_open, category)');
        Pg::enumCheck('house_requests', 'category', ['door_code', 'lift', 'lighting', 'water', 'heating', 'cleaning', 'other']);
        Pg::enumCheck('house_requests', 'place', ['entrance', 'stairs', 'lift', 'basement', 'yard', 'roof', 'other'], nullable: true);
        Pg::enumCheck('house_requests', 'status', ['new', 'reported', 'in_progress', 'resolved', 'closed']);
        Pg::enumCheck('house_requests', 'source', ['resident', 'staff']);
        DB::statement("ALTER TABLE house_requests ADD CONSTRAINT house_requests_reported_ref_check CHECK (status <> 'reported' OR (manager_ref IS NOT NULL AND reported_at IS NOT NULL))");
        DB::statement('ALTER TABLE house_requests ADD CONSTRAINT house_requests_floor_check CHECK (floor IS NULL OR floor BETWEEN -2 AND 40)');
        DB::statement('ALTER TABLE house_requests ADD CONSTRAINT house_requests_details_check CHECK (details IS NULL OR char_length(details) <= 500)');
        DB::statement('ALTER TABLE house_requests ADD CONSTRAINT house_requests_manager_ref_check CHECK (manager_ref IS NULL OR char_length(manager_ref) <= 60)');
        DB::statement('ALTER TABLE house_requests ADD CONSTRAINT house_requests_photo_check CHECK ((photo_path IS NULL) OR (photo_bytes IS NOT NULL AND photo_deleted_at IS NULL))');
        Pg::tenantFk('house_requests', 'section_id', 'sections');
        Pg::tenantFk('house_requests', 'created_by_apartment_id', 'apartments');

        Schema::create('house_request_supports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('building_id');
            $table->ulid('house_request_id');
            $table->unsignedBigInteger('apartment_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->unique(['house_request_id', 'apartment_id']);
            $table->index(['building_id', 'user_id']);
            $table->unique(['building_id', 'id']);
        });
        Pg::tenantFk('house_request_supports', 'house_request_id', 'house_requests', 'CASCADE');
        Pg::tenantFk('house_request_supports', 'apartment_id', 'apartments');

        Schema::create('stairwell_log_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('building_id');
            $table->unsignedBigInteger('section_id');
            $table->text('kind');
            $table->smallInteger('floor')->nullable();
            $table->timestampTz('occurred_at');
            $table->text('details')->nullable();
            $table->jsonb('public_note')->nullable();
            $table->text('photo_path')->nullable();
            $table->integer('photo_bytes')->nullable();
            $table->timestampTz('photo_deleted_at')->nullable();
            $table->boolean('photo_public')->default(false);
            $table->timestampTz('resolved_at')->nullable();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('source')->default('resident');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->index(['building_id', 'section_id', 'resolved_at']);
            $table->index(['building_id', 'created_by_user_id']);
            $table->unique(['building_id', 'id']);
        });
        Pg::enumCheck('stairwell_log_entries', 'kind', ['code_on_wall', 'damage', 'stranger', 'found', 'lost', 'other']);
        Pg::enumCheck('stairwell_log_entries', 'source', ['resident', 'staff']);
        DB::statement("ALTER TABLE stairwell_log_entries ADD CONSTRAINT stairwell_log_entries_no_code_check CHECK (kind <> 'code_on_wall' OR (details IS NULL AND photo_path IS NULL))");
        DB::statement("ALTER TABLE stairwell_log_entries ADD CONSTRAINT stairwell_log_entries_photo_public_check CHECK (NOT photo_public OR (kind IN ('found', 'lost') AND photo_path IS NOT NULL))");
        DB::statement('ALTER TABLE stairwell_log_entries ADD CONSTRAINT stairwell_log_entries_floor_check CHECK (floor IS NULL OR floor BETWEEN -2 AND 40)');
        DB::statement('ALTER TABLE stairwell_log_entries ADD CONSTRAINT stairwell_log_entries_details_check CHECK (details IS NULL OR char_length(details) <= 500)');
        DB::statement('ALTER TABLE stairwell_log_entries ADD CONSTRAINT stairwell_log_entries_photo_check CHECK ((photo_path IS NULL) OR (photo_bytes IS NOT NULL AND photo_deleted_at IS NULL))');
        Pg::tenantFk('stairwell_log_entries', 'section_id', 'sections');

        Schema::create('water_loss_months', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('building_id');
            $table->date('period');
            $table->decimal('house_m3', 12, 3);
            $table->decimal('apartments_m3', 12, 3);
            $table->decimal('loss_eur', 10, 2);
            $table->integer('apartments_count');
            $table->text('note')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->unique(['building_id', 'period']);
            $table->unique(['building_id', 'id']);
        });
        DB::statement('ALTER TABLE water_loss_months ADD COLUMN loss_m3 numeric(12,3) GENERATED ALWAYS AS (house_m3 - apartments_m3) STORED');
        DB::statement('ALTER TABLE water_loss_months ADD CONSTRAINT water_loss_months_period_check CHECK (extract(day FROM period) = 1)');
        DB::statement('ALTER TABLE water_loss_months ADD CONSTRAINT water_loss_months_values_check CHECK (house_m3 >= 0 AND apartments_m3 >= 0 AND loss_eur >= 0 AND apartments_count BETWEEN 1 AND 5000)');
        DB::statement('ALTER TABLE water_loss_months ADD CONSTRAINT water_loss_months_note_check CHECK (note IS NULL OR char_length(note) <= 300)');

        // prune:house-photos (majas_retention): photo columns of both tables, whole stairwell-log rows after 12 months.
        DB::unprepared(<<<'SQL'
GRANT SELECT ON house_requests TO majas_retention;
GRANT UPDATE (photo_path, photo_bytes, photo_deleted_at, updated_at) ON house_requests TO majas_retention;
GRANT SELECT, DELETE ON stairwell_log_entries TO majas_retention;
GRANT UPDATE (photo_path, photo_bytes, photo_deleted_at, photo_public, updated_at) ON stairwell_log_entries TO majas_retention;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS water_loss_months;
DROP TABLE IF EXISTS stairwell_log_entries;
DROP TABLE IF EXISTS house_request_supports;
DROP TABLE IF EXISTS house_requests;
SQL);
    }
};
