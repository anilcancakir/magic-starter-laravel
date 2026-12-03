<?php

namespace AnilcanCakir\MagicStarter\Tests\Support;

use AnilcanCakir\MagicStarter\Support\DeviceUserCodes;
use AnilcanCakir\MagicStarter\Tests\TestCase;

/**
 * Locks the user code a person types to approve a device: eight consonants, shown `XXXX-XXXX`, and read back from
 * whatever a person typed by keeping only the characters of the alphabet.
 */
final class DeviceUserCodesTest extends TestCase
{
    public function test_a_drawn_code_is_eight_characters_of_the_consonant_alphabet(): void
    {
        for ($draw = 0; $draw < 500; $draw++) {
            $this->assertMatchesRegularExpression('/^[BCDFGHJKLMNPQRSTVWXZ]{8}$/', DeviceUserCodes::draw());
        }
    }

    public function test_a_drawn_code_never_holds_a_vowel_or_a_digit(): void
    {
        $drawn = '';

        for ($draw = 0; $draw < 500; $draw++) {
            $drawn .= DeviceUserCodes::draw();
        }

        $this->assertDoesNotMatchRegularExpression('/[AEIOUY0-9]/', $drawn);
    }

    public function test_draws_differ(): void
    {
        $codes = [];

        for ($draw = 0; $draw < 50; $draw++) {
            $codes[] = DeviceUserCodes::draw();
        }

        $this->assertGreaterThan(45, count(array_unique($codes)));
    }

    public function test_normalise_uppercases_and_drops_every_character_outside_the_alphabet(): void
    {
        $this->assertSame('BCDFGHJK', DeviceUserCodes::normalise('bcdf-ghjk 1!'));
        $this->assertSame('BCDFGHJK', DeviceUserCodes::normalise('  BCDF GHJK  '));
        $this->assertSame('BCDFGHJK', DeviceUserCodes::normalise('bcdfaeiou-ghjk'));
        $this->assertSame('', DeviceUserCodes::normalise('aeiou 0123 -_!'));
    }

    public function test_normalise_reads_a_displayed_code_back_to_its_stored_form(): void
    {
        $code = DeviceUserCodes::draw();

        $this->assertSame($code, DeviceUserCodes::normalise(DeviceUserCodes::display($code)));
    }

    public function test_display_splits_the_code_in_two_halves(): void
    {
        $this->assertSame('BCDF-GHJK', DeviceUserCodes::display('BCDFGHJK'));
    }
}
