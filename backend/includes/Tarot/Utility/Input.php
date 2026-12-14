<?php

namespace Tarot\Utility;

use Tarot\Exception\ApiException;

/**
 * Small, stateless helpers for coercing and bounding untrusted request input.
 *
 * Centralizes the idioms that recur across services and controllers — a boolean
 * from a possibly-stringy flag, a whole number in its range, a trimmed text field
 * with a length limit — so they behave identically everywhere and the intent
 * reads at a glance.
 */
final class Input
{
    /**
     * Interpret a request value as a boolean. Unlike a plain `(bool)` cast, the
     * strings "false"/"0"/"off"/"" are read as false (via FILTER_VALIDATE_BOOLEAN),
     * which matches how flags arrive from JSON/urlencoded bodies. A missing
     * (null) value yields $default.
     */
    public static function bool(mixed $value, bool $default = false): bool
    {
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** A string, or a number as one; anything else (a list, an object) counts as empty. */
    public static function string(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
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
            $range = $max === PHP_INT_MAX ? "of {$min} or more" : "from {$min} to {$max}";
            throw new ApiException("{$label} must be a whole number {$range}.", 422, location: $location);
        }

        return $number;
    }

    /**
     * A text field as a string: trimmed unless $trim is false, and refused when
     * longer than $maxLen characters (multibyte-safe), never cut short. Anything
     * but a string or a number counts as empty.
     *
     * @param string $location Where the field was sent (`body.reading_name`), named in the refusal.
     * @throws ApiException 422, when it is too long.
     */
    public static function text(mixed $value, int $maxLen, string $location, bool $trim = true): string
    {
        $string = self::string($value);

        if ($trim) {
            $string = trim($string);
        }

        if (mb_strlen($string) > $maxLen) {
            $field = substr($location, (int) strrpos($location, '.') + 1);
            throw new ApiException("{$field} can be at most {$maxLen} characters.", 422, location: $location);
        }

        return $string;
    }

    /**
     * Like {@see text()}, but a value that is empty after trimming becomes
     * null — for optional columns that should store NULL rather than an empty
     * string. The stored value itself is only trimmed when $trim is true.
     *
     * @throws ApiException 422, when it is too long.
     */
    public static function nullableText(mixed $value, int $maxLen, string $location, bool $trim = true): ?string
    {
        $string = self::text($value, $maxLen, $location, $trim);

        return trim($string) === '' ? null : $string;
    }
}
