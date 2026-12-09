<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\AuditLogger;
use App\Auth\PasswordResetService;
use App\Models\User;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * majas:password-link {email} — support (ADR 0009): e-mail the account a one-time "set / reset your password" link
 * (60 min, fragment token, hashed). The link and token are never printed or logged, and no password is ever accepted
 * on the command line. Audited on the platform chain. Same effect as the person using "Aizmirsu paroli" themselves.
 */
#[AsCommand(name: 'majas:password-link')]
final class SendPasswordLink extends Command
{
    protected $signature = 'majas:password-link {email}';

    protected $description = 'E-mail a one-time link to set or reset the password of one account.';

    public function handle(PasswordResetService $resets): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::query()->where('email', $email)->whereNull('anonymised_at')->first();

        if ($user === null) {
            $this->error('No such account.');

            return self::FAILURE;
        }

        $resets->issueFor($user, null, setup: ! $user->hasPassword());
        AuditLogger::record('account.password_link_sent', $user, [(int) $user->id], platform: true, actorRole: 'console');

        $this->info('Link e-mailed (valid '.PasswordResetService::ttlMinutes().' min, single use). Earlier links no longer work.');

        return self::SUCCESS;
    }
}
