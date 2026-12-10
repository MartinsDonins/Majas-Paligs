<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AUTH-008 (R5): "Iestatiet paroli, lai turpmāk ieietu ātrāk" — after a login without a password, an account with a
 * verified e-mail and no password sees a dismissible nudge to "Ieeja un drošība". users.password_nudge_dismissed_at
 * remembers "Nerādīt vairs" for the account (every device). A UI preference only: in the GDPR export, nulled on
 * erasure.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('password_nudge_dismissed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('password_nudge_dismissed_at');
        });
    }
};
