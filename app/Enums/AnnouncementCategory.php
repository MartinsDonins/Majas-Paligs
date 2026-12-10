<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Category of a house announcement (INFO-004) and of a Web Push opt-in (UI-006). Polls have their own push
 * category (PushCategory::Polls); calendar reminders map their event kind onto one of these.
 */
enum AnnouncementCategory: string
{
    use HasLabel;

    case Outage = 'outage';
    case Meeting = 'meeting';
    case Parking = 'parking';
    case General = 'general';

    protected static function labelPrefix(): string
    {
        return 'announcement_category';
    }

    public function icon(): string
    {
        return match ($this) {
            self::Outage => 'droplet-off',
            self::Meeting => 'users',
            self::Parking => 'car',
            self::General => 'megaphone',
        };
    }
}
