<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Categories of a request to the manager (MGR-002): durvis/kods, lifts, apgaismojums, ūdens, siltums, tīrība, cits.
 */
enum HouseRequestCategory: string
{
    use HasLabel;

    case DoorCode = 'door_code';
    case Lift = 'lift';
    case Lighting = 'lighting';
    case Water = 'water';
    case Heating = 'heating';
    case Cleaning = 'cleaning';
    case Other = 'other';

    protected static function labelPrefix(): string
    {
        return 'house_category';
    }

    public function icon(): string
    {
        return match ($this) {
            self::DoorCode => 'door-closed',
            self::Lift => 'arrow-up-down',
            self::Lighting => 'lightbulb',
            self::Water => 'droplet',
            self::Heating => 'heater',
            self::Cleaning => 'sparkles',
            self::Other => 'circle-help',
        };
    }
}
