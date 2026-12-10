<?php

declare(strict_types=1);

namespace App\Services\Comms;

use Illuminate\Validation\ValidationException;

/**
 * Checks staff-written LV / RU texts (announcements, calendar, polls) before they are saved.
 *
 * - Door codes (INFO-004 "door-code pattern warning"; the chat analysis found codes written on walls): a number of
 *   3–8 digits next to "kods / durvis / domofons / код / дверь / домофон" or in a keypad form ("#1234", "1234#",
 *   "*1234") is refused with a calm explanation. The app never stores door codes (PLANNING §5 "Never build").
 * - Links must be https (they are rendered as plain text links, never as HTML).
 * Texts are plain text: Blade escapes them; nothing is rendered as HTML.
 */
final class TextLinter
{
    // keyword, then up to three short words ("kods tagad", "код двери теперь"), then 3–8 digits that are not a year;
    // or digits right before the keyword; or a keypad form.
    private const DOOR_CODE = '/(?:\\b(?:kod[sau]?|kodu|durv\\w*|domofon\\w*|code)|код\\w*|двер\\w*|домофон\\w*)(?:[^\\p{L}\\d]+\\p{L}{1,12}){0,3}[^\\p{L}\\d]{1,6}(?!(?:19|20)\\d\\d\\b)\\d{3,8}\\b|\\b\\d{3,8}\\W{0,12}(?:\\bkod[sau]?\\b|код\\w*)|[#*]\\s?\\d{3,8}\\b|\\b\\d{3,8}\\s?#/iu';

    private const INSECURE_LINK = '/\bhttp:\/\//i';

    /**
     * @param  array<string, string|null>  $fields  form field => text
     *
     * @throws ValidationException
     */
    public static function assertClean(array $fields): void
    {
        $errors = [];
        foreach ($fields as $field => $text) {
            if ($text === null || $text === '') {
                continue;
            }
            if (self::hasDoorCode($text)) {
                $errors[$field] = __('comms.lint.door_code');
            } elseif (preg_match(self::INSECURE_LINK, $text) === 1) {
                $errors[$field] = __('comms.lint.https_only');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public static function hasDoorCode(string $text): bool
    {
        return preg_match(self::DOOR_CODE, $text) === 1;
    }
}
