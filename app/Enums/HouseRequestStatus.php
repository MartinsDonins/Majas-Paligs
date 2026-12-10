<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * jauns → pieteikts pārvaldniekam (ar Nr. un datumu) → procesā → atrisināts; `closed` = slēgts bez remonta
 * (dublikāts / vairs nav aktuāls).
 */
enum HouseRequestStatus: string
{
    use HasLabel;

    case New = 'new';
    case Reported = 'reported';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';
    case Closed = 'closed';

    protected static function labelPrefix(): string
    {
        return 'house_status';
    }

    public function isOpen(): bool
    {
        return in_array($this, [self::New, self::Reported, self::InProgress], true);
    }

    public function icon(): string
    {
        return match ($this) {
            self::New => 'circle-dot',
            self::Reported => 'send',
            self::InProgress => 'wrench',
            self::Resolved => 'circle-check',
            self::Closed => 'circle-slash',
        };
    }

    public function chip(): string
    {
        return match ($this) {
            self::New => 'chip-warning',
            self::Reported, self::InProgress => '',
            self::Resolved => 'chip-success',
            self::Closed => '',
        };
    }
}
