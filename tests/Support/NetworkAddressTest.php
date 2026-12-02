<?php

namespace AnilcanCakir\MagicStarter\Tests\Support;

use AnilcanCakir\MagicStarter\Support\NetworkAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One IPv6 subscriber holds a whole /64, so both the limiter key and the "same network" judgement read an IPv6
 * address by its /64; an IPv4 address stands for itself.
 */
class NetworkAddressTest extends TestCase
{
    public function test_an_ipv4_address_is_its_own_key(): void
    {
        $this->assertSame('203.0.113.7', NetworkAddress::key('203.0.113.7'));
    }

    public function test_an_ipv6_address_collapses_to_its_64(): void
    {
        $this->assertSame('2001:db8:1:2::/64', NetworkAddress::key('2001:db8:1:2:aaaa::1'));
        $this->assertSame(NetworkAddress::key('2001:db8:1:2:aaaa::1'), NetworkAddress::key('2001:db8:1:2:bbbb::9'));
        $this->assertNotSame(NetworkAddress::key('2001:db8:1:2::1'), NetworkAddress::key('2001:db8:1:3::1'));
    }

    public function test_a_value_that_is_no_address_is_returned_as_is(): void
    {
        $this->assertSame('', NetworkAddress::key(''));
        $this->assertSame('not-an-ip', NetworkAddress::key('not-an-ip'));
    }

    /**
     * @return array<string, array{?string, ?string, bool}>
     */
    public static function pairs(): array
    {
        return [
            'one ipv4 address' => ['198.51.100.7', '198.51.100.7', true],
            'two ipv4 addresses' => ['198.51.100.7', '203.0.113.9', false],
            'one ipv6 64' => ['2001:db8:1:2::5', '2001:db8:1:2:ffff::1', true],
            'two ipv6 64s' => ['2001:db8:1:2::5', '2001:db8:1:3::5', false],
            'ipv4 against ipv6' => ['198.51.100.7', '2001:db8:1:2::5', false],
            'unknown first' => [null, '198.51.100.7', false],
            'unknown second' => ['198.51.100.7', null, false],
            'both unknown' => [null, null, false],
            'both empty' => ['', '', false],
        ];
    }

    #[DataProvider('pairs')]
    public function test_same_network(?string $first, ?string $second, bool $same): void
    {
        $this->assertSame($same, NetworkAddress::sameNetwork($first, $second));
    }
}
