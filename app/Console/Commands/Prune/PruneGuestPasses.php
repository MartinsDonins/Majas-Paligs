<?php

declare(strict_types=1);

namespace App\Console\Commands\Prune;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * prune:guest-passes — a digital guest pass (a guest's sealed plate) is deleted 90 days after it ended, whether it
 * ran out or was ended early (PARK-022, SECURITY.md retention table). Runs as majas_retention.
 */
#[AsCommand(name: 'prune:guest-passes')]
final class PruneGuestPasses extends Command
{
    protected $signature = 'prune:guest-passes';

    protected $description = 'Delete digital guest passes 90 days after they ended.';

    public function handle(): int
    {
        $deleted = DB::connection('pgsql_retention')
            ->delete("DELETE FROM guest_passes WHERE LEAST(ends_at, COALESCE(ended_at, ends_at)) < now() - interval '90 days'");

        $this->info("Deleted {$deleted} guest passes.");

        return self::SUCCESS;
    }
}
