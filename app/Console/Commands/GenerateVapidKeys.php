<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * majas:vapid-keys — generate the Web Push VAPID key pair (P-256, base64url). Prints it (to put into Coolify) or,
 * with --write, fills EMPTY values in a local .env. Never overwrites an existing key: a new key pair invalidates
 * every browser subscription (docs/SECURITY.md).
 */
#[AsCommand(name: 'majas:vapid-keys')]
final class GenerateVapidKeys extends Command
{
    protected $signature = 'majas:vapid-keys {--write : Fill empty WEBPUSH_VAPID_* values in the local .env}';

    protected $description = 'Generate the Web Push VAPID key pair.';

    public function handle(): int
    {
        $pair = VAPID::createVapidKeys();
        $keys = [
            'WEBPUSH_VAPID_PUBLIC_KEY' => (string) $pair['publicKey'],
            'WEBPUSH_VAPID_PRIVATE_KEY' => (string) $pair['privateKey'],
        ];

        if (! $this->option('write')) {
            foreach ($keys as $name => $value) {
                $this->line("{$name}={$value}");
            }
            $this->line('WEBPUSH_VAPID_SUBJECT=mailto:<platform address, not a person>');

            return self::SUCCESS;
        }

        $path = base_path('.env');
        if (! is_file($path)) {
            $this->error('.env not found.');

            return self::FAILURE;
        }

        $env = (string) file_get_contents($path);
        if (preg_match('/^WEBPUSH_VAPID_PRIVATE_KEY=\S+/m', $env) === 1) {
            $this->line('VAPID keys already set — kept.');

            return self::SUCCESS;
        }
        foreach ($keys as $name => $value) {
            $env = preg_match('/^'.$name.'=.*$/m', $env) === 1
                ? (string) preg_replace('/^'.$name.'=.*$/m', $name.'='.$value, $env)
                : rtrim($env)."\n{$name}={$value}\n";
            $this->info("{$name} written.");
        }
        file_put_contents($path, $env);

        return self::SUCCESS;
    }
}
