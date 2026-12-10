<?php

declare(strict_types=1);

namespace App\Services\House;

use App\Models\HouseRequest;
use App\Models\StairwellLogEntry;
use App\Services\Parking\PhotoRejected;
use App\Services\Parking\SightingPhotoProcessor;
use App\Tenancy\CurrentBuilding;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Photos of house requests and stairwell-log entries (round 5). The same hardening as sighting photos — finfo MIME
 * (jpeg / png / webp), ≤ 8 MB, ≤ 40 MP pre-decode, re-encoded JPEG ≤ 1600 px with EXIF / GPS stripped
 * (SightingPhotoProcessor) — on the PRIVATE disk under building/{id}/house/…, served only through
 * HousePhotoController with a 5-minute signed URL and the policy check. Building caps: 30 photos per day and
 * 300 MB stored across both tables; over a cap the report is still accepted, without the photo.
 */
final class HousePhotoStore
{
    public const BUILDING_PHOTOS_DAY = 30;

    public const BUILDING_PHOTO_MB = 300;

    public function __construct(private readonly SightingPhotoProcessor $processor) {}

    /**
     * Re-encode the uploaded file. Null when the building has no photo capacity left (the caller keeps the report).
     *
     * @throws PhotoRejected format | size | pixels
     */
    public function prepare(string $path): ?string
    {
        $jpeg = $this->processor->process($path);

        return $this->hasCapacity() ? $jpeg : null;
    }

    public function hasCapacity(): bool
    {
        $dayAgo = now()->subDay();
        $today = HouseRequest::query()->whereNotNull('photo_path')->where('created_at', '>', $dayAgo)->count()
            + StairwellLogEntry::query()->whereNotNull('photo_path')->where('created_at', '>', $dayAgo)->count();
        $bytes = (int) HouseRequest::query()->whereNotNull('photo_path')->sum('photo_bytes')
            + (int) StairwellLogEntry::query()->whereNotNull('photo_path')->sum('photo_bytes');

        return $today < self::BUILDING_PHOTOS_DAY && $bytes < self::BUILDING_PHOTO_MB * 1024 * 1024;
    }

    /**
     * Storage path of a new photo (the row id is known before the insert).
     */
    public static function pathFor(string $type, string $id): string
    {
        return 'building/'.CurrentBuilding::id().'/house/'.$type.'/'.$id.'.jpg';
    }

    public static function put(string $path, string $jpeg): void
    {
        self::disk()->put($path, $jpeg);
    }

    /**
     * 5-minute signed URL; HousePhotoController checks the policy (viewPhoto) again.
     */
    public static function url(string $type, string $id): string
    {
        return URL::temporarySignedRoute('building.house-photo', now()->addMinutes(5), [
            'building' => CurrentBuilding::get()->slug,
            'type' => $type,
            'id' => $id,
        ]);
    }

    public static function disk(): Filesystem
    {
        return Storage::disk((string) config('majas.house.photo_disk', 'local'));
    }
}
