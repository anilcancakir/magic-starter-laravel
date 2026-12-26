<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Contracts\AdministersBilling;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Names the application itself as the actor of {@see AdministersBilling::grant()}, for a grant no person made
 * (a referral reward, a migration of old customers).
 *
 * Such a grant has no `granted_by`, and its `billing_events` rows carry the `system` source instead of `admin`,
 * the row of its later expiry included. It signs nobody in: every credential it answers is empty.
 */
final class SystemActor implements Authenticatable
{
    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): null
    {
        return null;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): string
    {
        return '';
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return '';
    }
}
