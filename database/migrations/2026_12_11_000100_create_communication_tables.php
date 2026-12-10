<?php

declare(strict_types=1);

use Database\Support\Pg;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Round 5 — house communication (INFO-004 announcements + INFO-002 welcome page, INFO-006 calendar, INFO-010 polls,
 * UI-006 Web Push). Tenant tables follow MVP-SPEC §0: building_id NOT NULL, index led by building_id,
 * UNIQUE(building_id, id) and composite FKs to parents (a stairwell, a poll, an apartment of ANOTHER house can never
 * be referenced). Scope = the whole house (section_id NULL) or ONE stairwell.
 *
 * Personal data kept here is minimal and never shown per person:
 * - announcement_reads: who opened a notice — only the COUNT is ever rendered (read receipts as counts only);
 * - poll_votes: one row per APARTMENT (UNIQUE), results as counts; voted_by_user_id only for the voter's own export
 *   and erasure, nulled 30 days after the poll closed (comms:maintain);
 * - push_subscriptions / notification_preferences: platform account data (CoreDigify = controller, like passkeys):
 *   endpoint and keys only as APP_KEY ciphertext + a SHA-256 hash for uniqueness.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('building_id');
            $table->unsignedBigInteger('section_id')->nullable();
            $table->text('kind')->default('notice');
            $table->text('category')->default('general');
            $table->jsonb('title');
            $table->jsonb('body');
            $table->boolean('pinned')->default(false);
            $table->boolean('push_requested')->default(false);
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('pushed_at')->nullable();
            $table->integer('reads_archived')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->index(['building_id', 'published_at']);
            $table->unique(['building_id', 'id']);
        });
        Pg::enumCheck('announcements', 'kind', ['notice', 'welcome']);
        Pg::enumCheck('announcements', 'category', ['outage', 'meeting', 'parking', 'general']);
        Pg::tenantFk('announcements', 'section_id', 'sections');
        // One "Jaunajiem kaimiņiem" page per house, always house-wide.
        DB::statement("CREATE UNIQUE INDEX announcements_one_welcome ON announcements (building_id) WHERE kind = 'welcome'");
        DB::statement("ALTER TABLE announcements ADD CONSTRAINT announcements_welcome_scope_check CHECK (kind <> 'welcome' OR section_id IS NULL)");
        DB::statement('ALTER TABLE announcements ADD CONSTRAINT announcements_expiry_check CHECK (expires_at IS NULL OR published_at IS NULL OR expires_at > published_at)');

        Schema::create('announcement_reads', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('building_id');
            $table->ulid('announcement_id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('read_at')->useCurrent();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->unique(['announcement_id', 'user_id']);
            $table->index(['building_id', 'announcement_id']);
            $table->index(['building_id', 'user_id']);
            $table->unique(['building_id', 'id']);
        });
        Pg::tenantFk('announcement_reads', 'announcement_id', 'announcements', 'CASCADE');

        Schema::create('house_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('building_id');
            $table->unsignedBigInteger('section_id')->nullable();
            $table->text('kind');
            $table->jsonb('title');
            $table->jsonb('body')->nullable();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at')->nullable();
            $table->text('link_url')->nullable();
            $table->timestampTz('remind_at')->nullable();
            $table->timestampTz('reminded_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->index(['building_id', 'starts_at']);
            $table->index(['building_id', 'remind_at']);
            $table->unique(['building_id', 'id']);
        });
        Pg::enumCheck('house_events', 'kind', ['water', 'heating', 'lift', 'electricity', 'meeting', 'bis_vote', 'maintenance', 'other']);
        Pg::tenantFk('house_events', 'section_id', 'sections');
        DB::statement('ALTER TABLE house_events ADD CONSTRAINT house_events_period_check CHECK (ends_at IS NULL OR ends_at >= starts_at)');
        DB::statement("ALTER TABLE house_events ADD CONSTRAINT house_events_link_check CHECK (link_url IS NULL OR (link_url ~ '^https://' AND char_length(link_url) <= 500))");
        DB::statement('ALTER TABLE house_events ADD CONSTRAINT house_events_remind_check CHECK (remind_at IS NULL OR remind_at <= starts_at)');

        Schema::create('polls', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('building_id');
            $table->unsignedBigInteger('section_id')->nullable();
            $table->jsonb('question');
            $table->jsonb('body')->nullable();
            $table->timestampTz('opens_at');
            $table->timestampTz('closes_at');
            $table->timestampTz('closed_at')->nullable();
            $table->boolean('push_requested')->default(false);
            $table->timestampTz('pushed_at')->nullable();
            $table->timestampTz('voters_released_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->index(['building_id', 'closes_at']);
            $table->unique(['building_id', 'id']);
        });
        Pg::tenantFk('polls', 'section_id', 'sections');
        DB::statement('ALTER TABLE polls ADD CONSTRAINT polls_period_check CHECK (closes_at > opens_at)');

        Schema::create('poll_options', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('building_id');
            $table->ulid('poll_id');
            $table->smallInteger('position');
            $table->jsonb('label');
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            $table->unique(['poll_id', 'position']);
            $table->unique(['poll_id', 'id']);
            $table->index(['building_id', 'poll_id']);
            $table->unique(['building_id', 'id']);
        });
        Pg::tenantFk('poll_options', 'poll_id', 'polls', 'CASCADE');
        DB::statement('ALTER TABLE poll_options ADD CONSTRAINT poll_options_position_check CHECK (position BETWEEN 1 AND 8)');

        Schema::create('poll_votes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('building_id');
            $table->ulid('poll_id');
            $table->unsignedBigInteger('option_id');
            $table->unsignedBigInteger('apartment_id');
            $table->foreignId('voted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->foreign('building_id')->references('id')->on('buildings')->restrictOnDelete();
            // One vote per apartment (non-binding poll; the official vote is in BIS).
            $table->unique(['poll_id', 'apartment_id']);
            $table->index(['building_id', 'poll_id', 'option_id']);
            $table->index(['building_id', 'voted_by_user_id']);
            $table->unique(['building_id', 'id']);
        });
        Pg::tenantFk('poll_votes', 'poll_id', 'polls', 'CASCADE');
        Pg::tenantFk('poll_votes', 'apartment_id', 'apartments');
        // The chosen option must belong to the same poll.
        DB::statement('ALTER TABLE poll_votes ADD CONSTRAINT poll_votes_option_fk FOREIGN KEY (poll_id, option_id) REFERENCES poll_options (poll_id, id) ON DELETE CASCADE');

        // ---- Platform account data (no building_id): Web Push subscriptions and per-person preferences ----
        Schema::create('push_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('endpoint_hash', 64)->unique();
            $table->text('endpoint');
            $table->text('public_key');
            $table->text('auth_token');
            $table->text('content_encoding')->default('aes128gcm');
            $table->text('device_label')->nullable();
            $table->smallInteger('failures')->default(0);
            $table->timestampTz('last_success_at')->nullable();
            $table->timestampsTz();
            $table->index('user_id');
        });
        Pg::enumCheck('push_subscriptions', 'content_encoding', ['aes128gcm', 'aesgcm']);
        DB::statement('ALTER TABLE push_subscriptions ADD CONSTRAINT push_subscriptions_label_check CHECK (device_label IS NULL OR char_length(device_label) <= 60)');

        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->jsonb('categories')->default('[]');
            $table->smallInteger('quiet_from')->nullable();
            $table->smallInteger('quiet_to')->nullable();
            $table->boolean('email_digest')->default(false);
            $table->timestampTz('digest_sent_at')->nullable();
            $table->timestampsTz();
        });
        // Quiet hours as minutes after midnight (Europe/Riga); both or neither.
        DB::statement('ALTER TABLE notification_preferences ADD CONSTRAINT notification_preferences_quiet_check CHECK ((quiet_from IS NULL) = (quiet_to IS NULL) AND (quiet_from IS NULL OR (quiet_from BETWEEN 0 AND 1439 AND quiet_to BETWEEN 0 AND 1439)))');
    }

    public function down(): void
    {
        foreach (['notification_preferences', 'push_subscriptions', 'poll_votes', 'poll_options', 'polls', 'house_events', 'announcement_reads', 'announcements'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
