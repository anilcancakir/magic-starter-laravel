<?php

namespace AnilcanCakir\MagicStarter\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Checks a secret against a stored hash, for the same work when there is none.
 *
 * With `hashing.*.verify` off the hasher itself refuses a value that is no hash
 * without any work, and such an account is told apart by the time it takes.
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
            try {
                return Hash::check($value, $hash);
            } catch (RuntimeException) {
                // The hasher refuses a hash of another algorithm before it does any work. Only an account with a
                // stored value gets here, so an error or a quick answer would tell that it exists. The trace of the
                // caught exception holds the value and the hash, so another one is reported.
                report(new RuntimeException('The configured hasher cannot read a stored hash.'));
            }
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
