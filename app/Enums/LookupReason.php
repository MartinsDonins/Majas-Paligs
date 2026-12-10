<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * plate_lookups.reason_code (MVP-SPEC C.1): resident reason chips + declaration / sighting / guest-permit report (R4;
 * they all consume the same quota) + round 5 owner notice (its sent / not-registered answer is SHOWN) and problem report.
 */
enum LookupReason: string
{
    use HasLabel;

    case Blocking = 'blocking';
    case UnknownCar = 'unknown_car';
    case OwnCheck = 'own_check';
    case Other = 'other';
    case Declaration = 'declaration';
    case Sighting = 'sighting';
    case GuestReport = 'guest_report';
    case OwnerNotice = 'owner_notice';
    case ProblemReport = 'problem_report';

    protected static function labelPrefix(): string
    {
        return 'lookup_reason';
    }
}
