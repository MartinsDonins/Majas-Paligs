<?php

declare(strict_types=1);

namespace App\Console\Commands\Prune;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * prune:house-photos — round 5 house modules. Photos of requests and stairwell-log entries are deleted 30 days after
 * the request was resolved / closed or the entry resolved (file removed, photo_path cleared, photo_deleted_at set,
 * a public photo withdrawn); stairwell-log entries themselves after 12 months from resolution. Requests are house
 * history and stay (no photo, the reporter's note stays staff-only). Runs as majas_retention.
 */
#[AsCommand(name: 'prune:house-photos')]
final class PruneHousePhotos extends Command
{
    protected $signature = 'prune:house-photos';

    protected $description = 'Delete request / stairwell-log photos 30 days after closing and log entries 12 months after closing.';

    public function handle(): int
    {
        $db = DB::connection('pgsql_retention');
        $disk = Storage::disk((string) config('majas.house.photo_disk', 'local'));
        $photos = 0;

        $requests = $db->table('house_requests')
            ->whereNotNull('photo_path')
            ->whereNotNull('resolved_at')
            ->whereRaw("resolved_at < now() - interval '30 days'")
            ->get(['id', 'photo_path']);
        foreach ($requests as $row) {
            $disk->delete((string) $row->photo_path);
            $db->table('house_requests')->where('id', $row->id)->update(['photo_path' => null, 'photo_bytes' => null, 'photo_deleted_at' => now(), 'updated_at' => now()]);
            $photos++;
        }

        $entries = $db->table('stairwell_log_entries')
            ->whereNotNull('photo_path')
            ->whereNotNull('resolved_at')
            ->whereRaw("resolved_at < now() - interval '30 days'")
            ->get(['id', 'photo_path']);
        foreach ($entries as $row) {
            $disk->delete((string) $row->photo_path);
            $db->table('stairwell_log_entries')->where('id', $row->id)->update([
                'photo_path' => null, 'photo_bytes' => null, 'photo_deleted_at' => now(), 'photo_public' => false, 'updated_at' => now(),
            ]);
            $photos++;
        }

        $old = $db->table('stairwell_log_entries')->whereRaw("resolved_at < now() - interval '12 months'")->whereNotNull('photo_path')->pluck('photo_path');
        foreach ($old as $path) {
            $disk->delete((string) $path);
        }
        $records = $db->delete("DELETE FROM stairwell_log_entries WHERE resolved_at < now() - interval '12 months'");

        $this->info("Deleted {$photos} house photos and {$records} stairwell-log entries.");

        return self::SUCCESS;
    }
}
