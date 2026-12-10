<?php

declare(strict_types=1);

namespace App\Services\House;

/**
 * Outcome of a resident action in the house modules (create request / log entry).
 */
final readonly class HouseActionResult
{
    public const CREATED = 'created';

    public const LIMIT = 'limit';

    public const PHOTO_REJECTED = 'photo_rejected';

    public function __construct(
        public string $status,
        public ?string $id = null,
        public ?string $photoReason = null,
        public bool $photoDropped = false,
    ) {}
}
