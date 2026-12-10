<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Stairwell log entry kinds (INFO-011). `code_on_wall` never carries text or a photo (DB CHECK: no door-code storage);
 * only `found` / `lost` may show a staff-approved photo to the stairwell.
 */
enum StairwellLogKind: string
{
    use HasLabel;

    case CodeOnWall = 'code_on_wall';
    case Damage = 'damage';
    case Stranger = 'stranger';
    case Found = 'found';
    case Lost = 'lost';
    case Other = 'other';

    protected static function labelPrefix(): string
    {
        return 'log_kind';
    }

    public function allowsText(): bool
    {
        return $this !== self::CodeOnWall;
    }

    public function allowsPublicPhoto(): bool
    {
        return $this === self::Found || $this === self::Lost;
    }

    public function icon(): string
    {
        return match ($this) {
            self::CodeOnWall => 'key-round',
            self::Damage => 'hammer',
            self::Stranger => 'user-round-search',
            self::Found => 'package-search',
            self::Lost => 'search',
            self::Other => 'notebook-pen',
        };
    }
}
