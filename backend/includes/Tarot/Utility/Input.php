<?php

namespace Tarot\Utility;

use Tarot\Exception\ApiException;

/**
 * Small, stateless helpers for reading and bounding untrusted request input.
 *
 * Centralizes the idioms that recur across services and controllers — a yes or
 * no, an id, a whole number in its range, a trimmed text field with a length
 * limit — so they behave identically everywhere and the intent reads at a glance.
 *
 * A value of another kind than the field takes is refused with a 422, never read
 * as something near it: "false" would otherwise turn a flag on, and a list would
 * be saved as blank text. Null counts as left out. A form can only send text, so
 * a flag is also taken as "true" or "false", and a number as its digits.
 */
final class Input
{
    /**
     * A yes or no; $default when there is none.
     *
     * @param string $location Where the field was sent (`body.hide_user`), named in the refusal.
     * @throws ApiException 422, for anything else.
     */
    public static function bool(mixed $value, string $location = 'body', bool $default = false): bool
    {
        return match ($value) {
            null          => $default,
            true, 'true'  => true,
            false, 'false' => false,
            default       => throw new ApiException(self::field($location) . ' must be true or false.', 422, location: $location),
        };
    }

    /**
     * Text as it was sent; '' when there is none.
     *
     * @param string $location Where the field was sent (`body.email`), named in the refusal.
     * @throws ApiException 422, for anything else.
     */
    public static function string(mixed $value, string $location = 'body'): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new ApiException(self::field($location) . ' must be text.', 422, location: $location);
        }

        return $value;
    }

    /** An id, sent as a number or as its digits; 0, which nothing has, for anything else. */
    public static function id(mixed $value): int
    {
        return match (true) {
            is_int($value)                           => $value,
            is_string($value) && ctype_digit($value) => (int) $value,
            default                                  => 0,
        };
    }

    /**
     * A whole number from $min to $max, sent as a number or as its digits.
     *
     * @param string $location Where the field was sent (`body.total_cards`), named in the refusal.
     * @param string $label    What the refusal's message calls the field.
     * @throws ApiException 422, for anything else.
     */
    public static function int(mixed $value, int $min, int $max, string $location, string $label): int
    {
        // A boolean would pass for 1 or an empty string.
        $number = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($number === false) {
            $range = match (true) {
                $max !== PHP_INT_MAX => " from {$min} to {$max}",
                $min !== PHP_INT_MIN => " of {$min} or more",
                default              => '',
            };
            throw new ApiException("{$label} must be a whole number{$range}.", 422, location: $location);
        }

        return $number;
    }

    /**
     * A text field as a string: trimmed unless $trim is false, and refused when
     * longer than $maxLen characters (multibyte-safe), never cut short; '' when
     * there is none.
     *
     * @param string $location Where the field was sent (`body.reading_name`), named in the refusal.
     * @throws ApiException 422, when it is too long or not text.
     */
    public static function text(mixed $value, int $maxLen, string $location, bool $trim = true): string
    {
        $string = self::string($value, $location);

        if ($trim) {
            $string = trim($string);
        }

        if (mb_strlen($string) > $maxLen) {
            throw new ApiException(self::field($location) . " can be at most {$maxLen} characters.", 422, location: $location);
        }

        return $string;
    }

    /**
     * Like {@see text()}, but a value that is empty after trimming becomes
     * null — for optional columns that should store NULL rather than an empty
     * string. The stored value itself is only trimmed when $trim is true.
     *
     * @throws ApiException 422, when it is too long or not text.
     */
    public static function nullableText(mixed $value, int $maxLen, string $location, bool $trim = true): ?string
    {
        $string = self::text($value, $maxLen, $location, $trim);

        return trim($string) === '' ? null : $string;
    }

    /** The name of the field sent at $location: `email` for `body.email`. */
    private static function field(string $location): string
    {
        $dot = strrpos($location, '.');

        return $dot === false ? $location : substr($location, $dot + 1);
    }
}
