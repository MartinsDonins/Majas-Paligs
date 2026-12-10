<?php

declare(strict_types=1);

namespace App\Services\Parking;

/**
 * What a resident is told after "Paziņot auto īpašniekam" or "Ziņot par problēmu" (round 5).
 *
 * - Owner notice: SENT ("Paziņojums nosūtīts") or NOT_REGISTERED ("Auto nav reģistrēts šajā mājā — paziņojums nav
 *   nosūtīts") — the same yes / no as "Atrodi caurlaidi", logged and quota-counted like it. `repeat` = the owner was
 *   told about the same car and reason a moment ago, so this one counted as "+1" and nothing new was sent.
 * - Problem report: always SUBMITTED for an accepted report — never registered / not registered. `photoDropped` = kept
 *   without the photo (house photo caps).
 */
final readonly class ParkingReportResult
{
    public const SENT = 'sent';

    public const NOT_REGISTERED = 'not_registered';

    public const SUBMITTED = 'submitted';

    public const INVALID = 'invalid';

    public const INVALID_TEXT = 'invalid_text';

    public const LIMIT = 'limit';

    public const RATE_LIMITED = 'rate_limited';

    public const PHOTO_REJECTED = 'photo_rejected';

    public function __construct(
        public string $status,
        public bool $repeat = false,
        public bool $photoDropped = false,
        public ?int $retryAfter = null,
        public ?string $textError = null,
        public ?string $photoReason = null,
    ) {}
}
