<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a person can opt in to receive as a Web Push message (UI-006). The message itself never carries the
 * announcement text — only "<house>: <category text>" and a link (no personal data in push payloads).
 */
enum PushCategory: string
{
    use HasLabel;

    case Outage = 'outage';
    case Meeting = 'meeting';
    case Parking = 'parking';
    case General = 'general';
    case Polls = 'polls';
    /** "Kaimiņš ziņo par jūsu auto" (PARK-020 / PARK-024): a personal notice, never a house message (WebPushChannel). */
    case MyCar = 'my_car';

    protected static function labelPrefix(): string
    {
        return 'push_category';
    }

    public static function fromAnnouncement(AnnouncementCategory $category): self
    {
        return self::from($category->value);
    }
}
