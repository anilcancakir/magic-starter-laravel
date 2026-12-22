<?php

namespace AnilcanCakir\MagicStarter\Tests\Fixtures;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\Hash;

/**
 * The application's hasher, counting the work it is asked for.
 *
 * A check against an empty hash returns at once, so it is not counted.
 */
final class CountingHasher extends HashManager
{
    public int $checks = 0;

    public int $makes = 0;

    public string $checkedAgainst = '';

    /**
     * Bind the counter, before anything that keeps the hasher (the password broker) is resolved.
     */
    public static function install(Application $app): self
    {
        $hasher = new self($app);

        $app->instance('hash', $hasher);
        Hash::clearResolvedInstance('hash');

        return $hasher;
    }

    public function make(#[\SensitiveParameter] $value, array $options = [])
    {
        $this->makes++;

        return parent::make($value, $options);
    }

    public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = [])
    {
        if ((string) $hashedValue !== '') {
            $this->checks++;
            $this->checkedAgainst = $hashedValue;
        }

        return parent::check($value, $hashedValue, $options);
    }

    public function forget(): void
    {
        $this->checks = 0;
        $this->makes = 0;
    }
}
