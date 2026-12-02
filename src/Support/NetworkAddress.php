<?php

namespace AnilcanCakir\MagicStarter\Support;

use Illuminate\Http\Request;

/**
 * A source address read as the network it stands for.
 *
 * One IPv6 subscriber is routinely handed a whole /64, so an IPv6 address stands for its /64: keyed on the full
 * address, one host would hold 2^64 fresh limiter buckets, and two devices on one home network would read as two
 * networks. An IPv4 address stands for itself.
 */
final class NetworkAddress
{
    /**
     * The IPv4 address as is, an IPv6 address as its `/64` prefix (`2001:db8:1:2::/64`); anything that is not an
     * address comes back unchanged.
     */
    public static function key(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        return inet_ntop(substr((string) inet_pton($ip), 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * Whether both addresses are known and stand for one network. An unknown address matches nothing, itself included.
     */
    public static function sameNetwork(?string $first, ?string $second): bool
    {
        if ($first === null || $second === null || $first === '' || $second === '') {
            return false;
        }

        return self::key($first) === self::key($second);
    }

    /**
     * The ISO 3166-1 alpha-2 country Cloudflare's `CF-IPCountry` header places the caller in, or null (`XX` is its
     * word for an address it could not place).
     *
     * Informational only (a person reads it): without Cloudflare in front the caller writes the header itself, so it
     * never decides anything.
     */
    public static function country(Request $request): ?string
    {
        $country = strtoupper((string) $request->header('CF-IPCountry', ''));

        return preg_match('/^[A-Z]{2}$/', $country) === 1 && $country !== 'XX' ? $country : null;
    }
}
