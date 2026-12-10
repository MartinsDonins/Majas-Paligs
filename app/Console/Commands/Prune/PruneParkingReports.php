<?php

declare(strict_types=1);

namespace App\Console\Commands\Prune;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * prune:parking-reports — photos attached to parking problem reports are deleted on day 90 (file removed, photo_path
 * cleared, photo_deleted_at set); the report rows (with their "+1" reporter links, ON DELETE CASCADE) after 12 months
 * (PARK-021, SECURITY.md retention table). Runs as majas_retention.
 */
#[AsCommand(name: 'prune:parking-reports')]
final class PruneParkingReports extends Command
{
    protected $signature = 'prune:parking-reports';

    protected $description = 'Delete parking report photos after 90 days and parking report records after 12 months.';

    public function handle(): int
    {
        $db = DB::connection('pgsql_retention');
        $disk = Storage::disk((string) config('majas.parking.photo_disk', 'local'));

        $photos = $db->table('parking_reports')
            ->whereNotNull('photo_path')
            ->whereNull('photo_deleted_at')
            ->whereRaw("created_at < now() - interval '90 days'")
            ->get(['id', 'photo_path']);

        foreach ($photos as $row) {
            $disk->delete((string) $row->photo_path);
            $db->table('parking_reports')->where('id', $row->id)->update(['photo_path' => null, 'photo_deleted_at' => now()]);
        }

        $old = $db->table('parking_reports')->whereRaw("created_at < now() - interval '12 months'")->whereNotNull('photo_path')->pluck('photo_path');
        foreach ($old as $path) {
            $disk->delete((string) $path);
        }
        $records = $db->delete("DELETE FROM parking_reports WHERE created_at < now() - interval '12 months'");

        $this->info("Deleted {$photos->count()} parking report photos and {$records} parking report records.");

        return self::SUCCESS;
    }
}
