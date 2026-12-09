<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a guest-permit plate observation came from (ROUND2-SPEC §6.1): the issuer's list import, an officer, or (R4,
 * 2026-12-09) an approved resident's report on the "Viesa caurlaide" tab of "Atrodi caurlaidi".
 */
enum ObservationSource: string
{
    use HasLabel;

    case Import = 'import';
    case Officer = 'officer';
    case Resident = 'resident';

    protected static function labelPrefix(): string
    {
        return 'observation_source';
    }
}
