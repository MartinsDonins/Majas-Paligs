<?php

declare(strict_types=1);

namespace App\Services\Comms\Push;

use App\Enums\PushCategory;
use App\Jobs\SendHousePush;
use App\Models\Building;

/**
 * Entry point for "tell the house" (UI-006): queues ONE SendHousePush job after the surrounding transaction commits,
 * only when the house switched the `push` module on and the server has VAPID keys. The job picks the recipients
 * (members of the house / stairwell who opted in to the category) and fans out one SendUserPush per person, delayed
 * to the end of that person's quiet hours.
 */
final class HousePush
{
    public static function available(Building $building): bool
    {
        return $building->settings->moduleEnabled('push') && VapidConfig::enabled();
    }

    public static function dispatch(Building $building, PushCategory $category, ?int $sectionId, string $path, string $tag): bool
    {
        if (! self::available($building)) {
            return false;
        }

        SendHousePush::dispatch((int) $building->id, $category->value, $sectionId, $path, $tag)->afterCommit();

        return true;
    }
}
