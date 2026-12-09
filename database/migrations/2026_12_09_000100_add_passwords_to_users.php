<?php

declare(strict_types=1);

use Database\Support\Pg;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AUTH-007 (ADR 0009): e-mail + password as the primary way in.
 * - users.password_hash: Argon2id (Laravel hashing), NULL = no password (e-mail code / PIN / passkey only).
 * - users.password_set_at: when the password was last set (shown in "Ieeja un drošība", in the GDPR export).
 * - login_tokens.purpose `password_reset`: one-time "set / reset your password" link (fragment token, hashed, 60 min).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('password_hash')->nullable();
            $table->timestampTz('password_set_at')->nullable();
        });

        DB::statement('ALTER TABLE login_tokens DROP CONSTRAINT login_tokens_purpose_check');
        Pg::enumCheck('login_tokens', 'purpose', ['login', 'email_change_old', 'email_change_new', 'step_up', 'team_invite', 'password_reset']);
    }

    public function down(): void
    {
        DB::table('login_tokens')->where('purpose', 'password_reset')->delete();
        DB::statement('ALTER TABLE login_tokens DROP CONSTRAINT login_tokens_purpose_check');
        Pg::enumCheck('login_tokens', 'purpose', ['login', 'email_change_old', 'email_change_new', 'step_up', 'team_invite']);

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['password_hash', 'password_set_at']);
        });
    }
};
