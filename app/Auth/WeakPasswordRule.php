<?php

declare(strict_types=1);

namespace App\Auth;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Account password policy (ADR 0009, same idea as WeakPinRule): at least 10 characters (at most 128), and not
 * guessable. Refused:
 * - fewer than 5 different characters ("aaaaaaaaaa", "abababab12");
 * - a run on the keyboard, the alphabet or the digits, also reversed ("qwertyuiop", "1234567890", "йцукенгшщз"), also
 *   glued from such runs ("asdf123456", "qwer!123456");
 * - an entry of the bundled deny-list (resources/data/common-passwords.txt: the most common / breached passwords in
 *   EN, LV and RU), matched on the whole password and on its core — leading / trailing digits and symbols removed,
 *   common substitutions undone ("P@ssw0rd2024!" → "password");
 * - the account's own e-mail name or the product / house names ("kaimini", "majaspaligs", "puces").
 * No online lookup is made (Have I Been Pwned): a password never leaves the server.
 */
final class WeakPasswordRule implements ValidationRule
{
    /** @var array<string, true>|null */
    private static ?array $denyList = null;

    private const RUNS = [
        'abcdefghijklmnopqrstuvwxyz',
        'aābcčdeēfgģhiījkķlļmnņoprsštuūvzž',
        '01234567890123456789',
        'qwertyuiopasdfghjklzxcvbnm',
        'qwertzuiopasdfghjklyxcvbnm',
        '1qaz2wsx3edc4rfv5tgb6yhn7ujm8ik9ol0p',
        'йцукенгшщзхъфывапролджэячсмитьбю',
        'абвгдеёжзийклмнопрстуфхцчшщъыьэюя',
    ];

    public function __construct(private readonly ?string $email = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail(__('auth.password.too_short', ['min' => self::min()]));

            return;
        }

        $length = mb_strlen($value, 'UTF-8');

        if ($length < self::min()) {
            $fail(__('auth.password.too_short', ['min' => self::min()]));

            return;
        }

        if ($length > self::max()) {
            $fail(__('auth.password.too_long', ['max' => self::max()]));

            return;
        }

        if ($this->weakReason($value) !== null) {
            $fail(__('auth.password.weak'));
        }
    }

    public static function min(): int
    {
        return (int) config('majas.password.min_length', 10);
    }

    public static function max(): int
    {
        return (int) config('majas.password.max_length', 128);
    }

    /**
     * The deny class a password falls into, or null when it is acceptable (length is checked by validate()).
     */
    public function weakReason(#[\SensitiveParameter] string $password): ?string
    {
        $lower = mb_strtolower(trim($password), 'UTF-8');
        $chars = preg_split('//u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count(array_unique($chars)) < 5) {
            return 'few_characters';
        }

        $compact = (string) preg_replace('/[\s\-_.]+/u', '', $lower);
        if (mb_strlen($compact, 'UTF-8') >= 6 && self::isRun($compact)) {
            return 'sequence';
        }

        // Glued runs: every letter / digit block is itself a run ("asdf123456", "qwer!123456", "654321zyx").
        $blocks = preg_split('/[^\p{L}\p{N}]+|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', $compact, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($blocks !== [] && array_filter($blocks, static fn (string $b): bool => mb_strlen($b, 'UTF-8') < 3 || ! self::isRun($b)) === []) {
            return 'sequence';
        }

        $list = self::denyList();
        if (isset($list[$lower]) || isset($list[$compact])) {
            return 'common';
        }

        $core = self::core($compact);
        if ($core === '' || isset($list[$core]) || isset($list[self::unleet($core)])) {
            return 'common';
        }

        foreach ($this->contextWords() as $word) {
            if (str_contains($compact, $word) || str_contains(self::unleet($compact), $word)) {
                return 'personal';
            }
        }

        return null;
    }

    /**
     * Words of THIS account and of the product that must not be the password's backbone.
     *
     * @return list<string>
     */
    private function contextWords(): array
    {
        $words = ['kaimini', 'kaimiņi', 'majaspaligs', 'mājaspalīgs', 'coredigify', 'puces', 'pūces'];

        if ($this->email !== null && str_contains($this->email, '@')) {
            $local = mb_strtolower(explode('@', $this->email)[0], 'UTF-8');
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $local, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if (mb_strlen($part, 'UTF-8') >= 4) {
                    $words[] = $part;
                }
            }
        }

        return $words;
    }

    /** Leading / trailing digits and symbols removed: "!!Parole2024" → "parole". */
    private static function core(string $value): string
    {
        return (string) preg_replace('/^[^\p{L}]+|[^\p{L}]+$/u', '', self::unleet($value));
    }

    /** Common substitutions undone, only inside the word ("p@ssw0rd" → "password"; trailing digits stay digits). */
    private static function unleet(string $value): string
    {
        $inner = (string) preg_replace_callback('/(?<=\p{L})[@0134$5!7]+(?=\p{L})/u', static fn (array $m): string => strtr($m[0], [
            '@' => 'a', '0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '$' => 's', '5' => 's', '!' => 'i', '7' => 't',
        ]), $value);

        // A leading "@" / "$" (e.g. "@dmin12345") is a letter, too.
        return (string) preg_replace_callback('/^[@$](?=\p{L})/u', static fn (array $m): string => $m[0] === '@' ? 'a' : 's', $inner);
    }

    private static function isRun(string $value): bool
    {
        foreach (self::RUNS as $run) {
            if (str_contains($run, $value) || str_contains(self::reverse($run), $value)) {
                return true;
            }
        }

        return false;
    }

    private static function reverse(string $value): string
    {
        return implode('', array_reverse(preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }

    /**
     * @return array<string, true>
     */
    private static function denyList(): array
    {
        if (self::$denyList === null) {
            $path = resource_path('data/common-passwords.txt');
            $lines = is_file($path) ? (array) file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
            self::$denyList = [];
            foreach ($lines as $line) {
                $line = mb_strtolower(trim((string) $line), 'UTF-8');
                if ($line !== '' && ! str_starts_with($line, '#')) {
                    self::$denyList[$line] = true;
                }
            }
        }

        return self::$denyList;
    }
}
