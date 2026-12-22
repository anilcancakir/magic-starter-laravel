<?php

namespace AnilcanCakir\MagicStarter\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Checks a secret against a stored hash, for the same work when there is none.
 */
class HashCheck
{
    /**
     * The cache entry of the hash that stands in for a missing one.
     */
    private const STAND_IN_KEY = 'magic-starter:stand-in-hash';

    /**
     * @param  string  $hash  The stored hash, or an empty string when nothing is stored, which never passes.
     */
    public function passes(#[\SensitiveParameter] string $value, #[\SensitiveParameter] string $hash): bool
    {
        if ($hash !== '') {
            return Hash::check($value, $hash);
        }

        Hash::check($value, $this->standInHash());

        return false;
    }

    /**
     * A hash as expensive to check as a stored one, made once per hashing configuration.
     *
     * It is cached because making it costs as much as checking it.
     */
    private function standInHash(): string
    {
        $hash = Cache::get(self::STAND_IN_KEY);

        if (! is_string($hash) || Hash::needsRehash($hash)) {
            $hash = Hash::make(Str::random(40));
            Cache::forever(self::STAND_IN_KEY, $hash);
        }

        return $hash;
    }
}
