<?php

declare(strict_types=1);

namespace App\Services\House;

/**
 * "Never build door-code storage" (PLANNING §5): a request about the door / code may not carry a run of three or more
 * digits (with or without spaces, dots or dashes between them) — that is what a written-down code looks like. The
 * stairwell log's `code_on_wall` kind accepts no text at all (DB CHECK).
 */
final class DoorCodeGuard
{
    public static function looksLikeCode(?string $text): bool
    {
        if ($text === null || $text === '') {
            return false;
        }

        return preg_match('/\d[\s.\-\/]{0,2}\d[\s.\-\/]{0,2}\d/u', $text) === 1;
    }
}
