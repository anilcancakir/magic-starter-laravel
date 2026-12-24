<?php

namespace AnilcanCakir\MagicStarter\Tests\Support;

use AnilcanCakir\MagicStarter\Support\DeviceUserCodes;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Locks the user code a person types to approve a device: eight consonants, shown `XXXX-XXXX`, and read back from
 * whatever a person typed by keeping only the characters of the alphabet.
 */
final class DeviceUserCodesTest extends TestCase
{
    /** Lower case with digits, without the characters that read alike (0, 1, i, l, o). */
    private const OWN_ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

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

    public function test_a_shape_of_the_hosts_own_is_drawn_read_back_and_shown(): void
    {
        $this->shape([
            'alphabet' => self::OWN_ALPHABET,
            'length' => 6,
            'group' => 0,
        ]);

        for ($draw = 0; $draw < 200; $draw++) {
            $this->assertMatchesRegularExpression('/^[' . self::OWN_ALPHABET . ']{6}$/', DeviceUserCodes::draw());
        }

        $this->assertSame('k7m2xp', DeviceUserCodes::display('k7m2xp'));
        $this->assertSame('k7m2xp', DeviceUserCodes::normalise(' K7M-2XP 01lo'));
    }

    public function test_the_group_sets_where_the_hyphens_stand(): void
    {
        $this->shape(['group' => 3]);
        $this->assertSame('BCD-FGH-JK', DeviceUserCodes::display('BCDFGHJK'));

        // As long as the code or longer, there is nothing to part.
        $this->shape(['group' => 8]);
        $this->assertSame('BCDFGHJK', DeviceUserCodes::display('BCDFGHJK'));
    }

    public function test_a_key_left_out_or_null_keeps_the_shipped_shape(): void
    {
        foreach ([null, [], ['alphabet' => null, 'length' => null, 'group' => null]] as $shape) {
            $this->shape($shape);

            $this->assertMatchesRegularExpression('/^[BCDFGHJKLMNPQRSTVWXZ]{8}$/', DeviceUserCodes::draw());
            $this->assertSame('BCDF-GHJK', DeviceUserCodes::display('BCDFGHJK'));
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>|string, 1: string}>
     */
    public static function unusableShapes(): array
    {
        return [
            'a character twice' => [['alphabet' => 'BCDFGHJKLMNPQRSTVWXZB'], 'alphabet'],
            'two cases of one letter' => [['alphabet' => 'BCDFGHJKLMNPQRSTVWXZb'], 'alphabet'],
            'a hyphen, which is dropped from a typed code' => [['alphabet' => 'BCDFGHJKLMNPQRSTVWXZ-'], 'alphabet'],
            'a letter of more than one byte' => [['alphabet' => 'BCDFGHJKLMNPQRSTVWXZÇ'], 'alphabet'],
            // Its second byte is a letter in some locales.
            'a letter whose bytes read as letters' => [['alphabet' => 'BCDFGHJKLMNPQRSTVWXZê'], 'alphabet'],
            'an empty alphabet' => [['alphabet' => ''], 'alphabet'],
            'no text' => [['alphabet' => ['B', 'C']], 'alphabet'],
            'longer than the column' => [['length' => 9], 'length'],
            'no length' => [['length' => 0], 'length'],
            'too few codes to guess among' => [['length' => 6], '2^28'],
            'a length that is no whole number' => [['length' => '7.9'], 'length'],
            'a negative group' => [['group' => -1], 'group'],
            'a group that is no whole number' => [['group' => '0.5'], 'group'],
            'no list of keys' => ['BCDFGHJKLMNPQRSTVWXZ', 'user_code'],
        ];
    }

    /**
     * @param  array<string, mixed>|string  $shape
     */
    #[DataProvider('unusableShapes')]
    public function test_an_unusable_shape_is_refused_and_named(array|string $shape, string $named): void
    {
        $this->shape($shape);

        $uses = [
            'draw' => fn (): string => DeviceUserCodes::draw(),
            'normalise' => fn (): string => DeviceUserCodes::normalise('BCDF-GHJK'),
            'display' => fn (): string => DeviceUserCodes::display('BCDFGHJK'),
        ];

        foreach ($uses as $name => $use) {
            try {
                $use();
                $this->fail("{$name}() took an unusable shape.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($named, $exception->getMessage(), $name);
            }
        }
    }

    /**
     * @param  array<string, mixed>|string|null  $shape
     */
    private function shape(array|string|null $shape): void
    {
        config()->set('magic-starter.device_code.user_code', $shape);
    }
}
