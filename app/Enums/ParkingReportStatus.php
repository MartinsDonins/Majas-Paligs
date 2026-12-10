<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * parking_reports.status (round 5, PARK-021): jauns / pārbaudīts / brīdinājums izlikts / nodots pārvaldniekam /
 * noraidīts. Reporters see only "nodots" (new) or "izskatīts" (any other state) — never the officer's working state.
 */
enum ParkingReportStatus: string
{
    use HasLabel;

    case New = 'new';
    case Checked = 'checked';
    case WarningPlaced = 'warning_placed';
    case Forwarded = 'forwarded';
    case Rejected = 'rejected';

    protected static function labelPrefix(): string
    {
        return 'parking_report_status';
    }
}
