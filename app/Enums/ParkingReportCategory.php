<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * parking_reports.category (round 5, PARK-020 / PARK-021). "Paziņot auto īpašniekam" offers the owner-notice reasons,
 * "Ziņot par problēmu" the problem categories; both land in the same officer queue.
 */
enum ParkingReportCategory: string
{
    use HasLabel;

    case Alarm = 'alarm';
    case Lights = 'lights';
    case Window = 'window';
    case Blocking = 'blocking';
    case Damage = 'damage';
    case NoPermit = 'no_permit';
    case DisabledSpot = 'disabled_spot';
    case Other = 'other';

    /**
     * "Paziņot auto īpašniekam": signalizācija skan / gaismas ieslēgtas / logs vaļā / aizšķērso izbrauktuvi /
     * bojājums vai negadījums / cits.
     *
     * @return list<self>
     */
    public static function ownerNotice(): array
    {
        return [self::Alarm, self::Lights, self::Window, self::Blocking, self::Damage, self::Other];
    }

    /**
     * "Ziņot par problēmu": nav caurlaides / aizšķērso / invalīdu vieta / signalizācija / cits.
     *
     * @return list<self>
     */
    public static function problem(): array
    {
        return [self::NoPermit, self::Blocking, self::DisabledSpot, self::Alarm, self::Other];
    }

    protected static function labelPrefix(): string
    {
        return 'parking_report_category';
    }
}
