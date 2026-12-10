<?php

declare(strict_types=1);

namespace App\Services\Parking;

/**
 * Short free text a resident may add to a parking report (round 5: the note of "Paziņot auto īpašniekam", the place of a
 * problem report). Whitespace is collapsed and control characters removed; the text is refused (code) when it is too
 * long, holds a link / e-mail address, or a phone-number-like run of 6+ digits (separators ignored). It is staff-only
 * data: never mailed, pushed, shown to the car's apartment or put into the audit log.
 */
final class ShortText
{
    public const TOO_LONG = 'too_long';

    public const LINK = 'link';

    public const PHONE = 'phone';

    /**
     * @return array{0: ?string, 1: ?string} [cleaned text or null when empty, error code or null]
     */
    public static function clean(?string $text, int $max): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}\x{200B}-\x{200F}\x{2028}-\x{202E}]/u', ' ', (string) $text)));

        if ($text === '') {
            return [null, null];
        }

        if (mb_strlen($text) > $max) {
            return [null, self::TOO_LONG];
        }

        if (preg_match('~(https?:|www\.|@|\b[a-z0-9-]+\.(lv|com|ru|eu|net|org|io|me|info)\b)~iu', $text) === 1) {
            return [null, self::LINK];
        }

        if (preg_match('/\d{6,}/', (string) preg_replace('/[\s\-\.\(\)\/+]/u', '', $text)) === 1) {
            return [null, self::PHONE];
        }

        return [$text, null];
    }
}
