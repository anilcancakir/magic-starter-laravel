<?php

namespace AnilcanCakir\MagicStarter\Support;

/**
 * The code a person types to approve a device-code sign-in (RFC 8628 section 6.1): eight characters of twenty
 * consonants, about 34 bits, with no vowel to spell a word and no digit to confuse with a letter.
 *
 * It is stored as {@see draw()} returns it and shown {@see display()}ed as `XXXX-XXXX`; the hyphen and the case are
 * never part of the code, and {@see normalise()} reads whatever a person typed back to the stored form.
 */
final class DeviceUserCodes
{
    /**
     * The characters a code is drawn from, and the only ones {@see normalise()} keeps.
     */
    public const ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';

    public const LENGTH = 8;

    /**
     * A fresh code in its stored form, drawn from a CSPRNG.
     */
    public static function draw(): string
    {
        $code = '';
        $last = strlen(self::ALPHABET) - 1;

        for ($index = 0; $index < self::LENGTH; $index++) {
            $code .= self::ALPHABET[random_int(0, $last)];
        }

        return $code;
    }

    /**
     * The stored form of what a person typed: upper case, every character outside the alphabet dropped (the
     * hyphen, blanks, a vowel or digit typed by mistake). The result is not length-checked: a lookup simply misses.
     */
    public static function normalise(string $typed): string
    {
        return (string) preg_replace('/[^' . self::ALPHABET . ']/', '', strtoupper($typed));
    }

    /**
     * The stored code as a device shows it, `XXXX-XXXX`.
     */
    public static function display(string $code): string
    {
        return substr($code, 0, 4) . '-' . substr($code, 4);
    }
}
