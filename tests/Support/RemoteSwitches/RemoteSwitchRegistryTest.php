<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\RemoteSwitches;

use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A registration mistake fails the host's boot instead of leaving a route unguarded.
 */
class RemoteSwitchRegistryTest extends TestCase
{
    public function test_it_answers_what_was_defined_in_order(): void
    {
        $registry = new RemoteSwitchRegistry;
        $registry->define(key: 'photo_upload', label: 'Photo upload', failClosed: true);
        $registry->define(key: 'comments', label: 'Comments', failClosed: false);

        $this->assertSame(['photo_upload', 'comments'], array_keys($registry->all()));
        $this->assertSame('Photo upload', $registry->get('photo_upload')->label);
        $this->assertTrue($registry->get('photo_upload')->failClosed);
        $this->assertFalse($registry->get('comments')->failClosed);
        $this->assertNull($registry->find('missing'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedKeys(): array
    {
        return [
            'blank' => [' '],
            'too long for the column' => [str_repeat('a', 101)],
            // Laravel splits middleware parameters on a comma, so the route could never name it.
            'comma' => ['photo,upload'],
            'already defined' => ['taken'],
        ];
    }

    #[DataProvider('refusedKeys')]
    public function test_it_refuses_a_key_no_route_or_row_could_carry(string $key): void
    {
        $registry = new RemoteSwitchRegistry;
        $registry->define('taken', 'Taken', false);

        $this->expectException(InvalidArgumentException::class);

        $registry->define($key, 'Label', false);
    }

    public function test_an_undefined_key_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new RemoteSwitchRegistry)->get('missing');
    }
}
