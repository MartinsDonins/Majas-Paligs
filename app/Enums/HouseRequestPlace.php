<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where in the house the problem is (structured, so other residents can recognise it without free text).
 */
enum HouseRequestPlace: string
{
    use HasLabel;

    case Entrance = 'entrance';
    case Stairs = 'stairs';
    case Lift = 'lift';
    case Basement = 'basement';
    case Yard = 'yard';
    case Roof = 'roof';
    case Other = 'other';

    protected static function labelPrefix(): string
    {
        return 'house_place';
    }
}
