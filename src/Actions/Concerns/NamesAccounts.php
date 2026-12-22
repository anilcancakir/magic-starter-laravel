<?php

namespace AnilcanCakir\MagicStarter\Actions\Concerns;

use Illuminate\Support\Str;

/**
 * The stored name of an account that may have been created without one.
 */
trait NamesAccounts
{
    /**
     * The given name, else the address's local part, because the `name` column is required.
     */
    private function accountName(?string $name, ?string $email): string
    {
        $name = trim((string) $name);

        if ($name !== '') {
            return $name;
        }

        $localPart = Str::before((string) $email, '@');

        return $localPart !== '' ? $localPart : 'User';
    }
}
