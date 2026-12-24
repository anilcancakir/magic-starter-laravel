<?php

namespace AnilcanCakir\MagicStarter\Support;

use RuntimeException;

/**
 * The code a person types to approve a device-code sign-in (RFC 8628 section 6.1). As shipped it is eight characters
 * of twenty consonants, about 34 bits, with no vowel to spell a word and no digit to confuse with a letter, shown
 * `XXXX-XXXX`. `device_code.user_code` gives it another shape.
 *
 * It is stored as {@see draw()} returns it; the hyphens and the case are never part of the code, and
 * {@see normalise()} reads whatever a person typed back to the stored form.
 *
 * The client types and reads the same code, so `magic_starter.device_code` there holds the same shape. A configured
 * shape that cannot work throws a {@see RuntimeException} rather than falling back: codes of another shape than the
 * client's would be refused with nothing to say why. Issuing, looking up and deciding all throw.
 */
final class DeviceUserCodes
{
    /**
     * The shipped alphabet.
     */
    public const ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';

    /**
     * The shipped length, and the longest: `device_codes.user_code` holds no more.
     */
    public const LENGTH = 8;

    /**
     * The shipped number of characters between two hyphens.
     */
    public const GROUP = 4;

    /**
     * How many different codes a shape has to allow, 28 bits: with fewer, guessing at live codes gets practical
     * within the limits on the approver's endpoints.
     */
    private const FEWEST_CODES = 2 ** 28;

    /**
     * A fresh code in its stored form, drawn from a CSPRNG.
     */
    public static function draw(): string
    {
        ['alphabet' => $alphabet, 'length' => $length] = self::shape();

        $code = '';
        $last = strlen($alphabet) - 1;

        for ($index = $length; $index > 0; $index--) {
            $code .= $alphabet[random_int(0, $last)];
        }

        return $code;
    }

    /**
     * The stored form of what a person typed: each letter in the alphabet's own case, every character outside the
     * alphabet dropped (the hyphen, blanks, one typed by mistake). The result is not length-checked: a lookup simply
     * misses.
     */
    public static function normalise(string $typed): string
    {
        ['alphabet' => $alphabet] = self::shape();
        $stored = array_combine(str_split(strtolower($alphabet)), str_split($alphabet));

        return implode('', array_map(
            fn (string $character): string => $stored[$character] ?? '',
            str_split(strtolower($typed)),
        ));
    }

    /**
     * The stored code as a device shows it, `XXXX-XXXX` as shipped.
     */
    public static function display(string $code): string
    {
        ['group' => $group] = self::shape();

        return $group === 0 ? $code : implode('-', str_split($code, $group));
    }

    /**
     * The whole shape, checked together, so an unusable part stops every use of a code and not only the uses that
     * read that part.
     *
     * @return array{alphabet: string, length: int, group: int<0, max>}
     */
    private static function shape(): array
    {
        $alphabet = self::alphabet();

        return [
            'alphabet' => $alphabet,
            'length' => self::length($alphabet),
            'group' => self::group(),
        ];
    }

    /**
     * ASCII letters and digits, each once in either case, since a typed code is read without regard to case.
     */
    private static function alphabet(): string
    {
        $alphabet = self::configured('alphabet') ?? self::ALPHABET;

        // Not ctype_alnum(), which takes a byte of `ê` for a letter in some locales.
        if (! is_string($alphabet)
            || preg_match('/\A[A-Za-z0-9]+\z/', $alphabet) !== 1
            || strlen(count_chars(strtolower($alphabet), 3)) !== strlen($alphabet)
        ) {
            throw self::unusable('alphabet', 'has to be ASCII letters and digits, none of them twice in either case');
        }

        return $alphabet;
    }

    private static function length(string $alphabet): int
    {
        $length = filter_var(self::configured('length') ?? self::LENGTH, FILTER_VALIDATE_INT);

        if ($length === false || $length < 1 || $length > self::LENGTH) {
            throw self::unusable('length', 'has to be a whole number between 1 and ' . self::LENGTH);
        }

        if (strlen($alphabet) ** $length < self::FEWEST_CODES) {
            throw self::unusable('length', 'is too short for its alphabet: a shape has to allow at least 2^28 codes');
        }

        return $length;
    }

    /**
     * @return int<0, max>
     */
    private static function group(): int
    {
        $group = filter_var(self::configured('group') ?? self::GROUP, FILTER_VALIDATE_INT);

        if ($group === false || $group < 0) {
            throw self::unusable('group', 'has to be 0, for no hyphen, or a whole number of characters');
        }

        return $group;
    }

    /**
     * The host's value for a key of the shape, null where it gives none.
     */
    private static function configured(string $key): mixed
    {
        $shape = config('magic-starter.device_code.user_code') ?? [];

        if (! is_array($shape)) {
            throw new RuntimeException(
                'magic-starter.device_code.user_code has to be an array of alphabet, length and group.',
            );
        }

        return $shape[$key] ?? null;
    }

    private static function unusable(string $key, string $why): RuntimeException
    {
        return new RuntimeException("magic-starter.device_code.user_code.{$key} {$why}.");
    }
}
