<?php

namespace AnilcanCakir\MagicStarter\Http\Requests\Concerns;

use Illuminate\Support\Str;
use LogicException;

/**
 * Adds an application's own rules to a request of the package without letting them redefine a package field.
 */
trait MergesApplicationRules
{
    /**
     * Every field the registration and profile requests and their actions read, in any configuration. A field
     * that is off today stays reserved: an application rule would otherwise let a request set it.
     */
    private const RESERVED_FIELDS = [
        'code',
        'confirmation_token',
        'current_password',
        'email',
        'email_verified_at',
        'invitation',
        'locale',
        'name',
        'password',
        'password_confirmation',
        'phone',
        'subscribe_newsletter',
        'timezone',
    ];

    /**
     * @param  array<string, mixed>  $rules  the package's own
     * @param  array<string, mixed>  $added  the application's
     * @return array<string, mixed>
     *
     * @throws LogicException When an added key names a field of the package, or holds a wildcard that could.
     */
    protected function withApplicationRules(array $rules, array $added): array
    {
        foreach (array_keys($added) as $key) {
            $field = Str::before((string) $key, '.');

            if (in_array($field, self::RESERVED_FIELDS, true) || str_contains($field, '*')) {
                throw new LogicException("[{$key}] is a field of the package and cannot be redefined.");
            }
        }

        return [...$rules, ...$added];
    }
}
