<?php

declare(strict_types=1);

namespace App\Services\Parking;

/**
 * Outcome of a resident's guest-permit report (R4). The only registry datum the resident receives is `permitFound`
 * (is that guest permit NUMBER in the house register) — never anything about the plate or an apartment.
 */
final readonly class GuestReportResult
{
    public const OK = 'ok';

    public const INVALID_PLATE = 'invalid_plate';

    public const INVALID_NUMBER = 'invalid_number';

    public const RATE_LIMITED = 'rate_limited';

    public function __construct(
        public string $status,
        public ?bool $permitFound = null,
        public ?int $retryAfter = null,
    ) {}

    public function ok(): bool
    {
        return $this->status === self::OK;
    }
}
