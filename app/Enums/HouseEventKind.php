<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Kind of a house calendar entry (INFO-006): planned outages, meetings, BIS vote deadlines, maintenance visits.
 */
enum HouseEventKind: string
{
    use HasLabel;

    case Water = 'water';
    case Heating = 'heating';
    case Lift = 'lift';
    case Electricity = 'electricity';
    case Meeting = 'meeting';
    case BisVote = 'bis_vote';
    case Maintenance = 'maintenance';
    case Other = 'other';

    protected static function labelPrefix(): string
    {
        return 'house_event_kind';
    }

    /**
     * The push category a reminder of this kind is sent under (the person's opt-in decides).
     */
    public function pushCategory(): PushCategory
    {
        return match ($this) {
            self::Water, self::Heating, self::Lift, self::Electricity => PushCategory::Outage,
            self::Meeting, self::BisVote => PushCategory::Meeting,
            self::Maintenance, self::Other => PushCategory::General,
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Water => 'droplet-off',
            self::Heating => 'heater',
            self::Lift => 'arrow-up-down',
            self::Electricity => 'zap-off',
            self::Meeting => 'users',
            self::BisVote => 'vote',
            self::Maintenance => 'wrench',
            self::Other => 'calendar',
        };
    }
}
