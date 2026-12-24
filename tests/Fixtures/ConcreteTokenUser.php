<?php

namespace AnilcanCakir\MagicStarter\Tests\Fixtures;

use AnilcanCakir\MagicStarter\Models\PushDevice;
use AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\HasApiTokens;

/**
 * A user that signs in with a token, has devices and can turn on a second factor, with no Filament
 * contract, so tests of the signed-in routes also run in CI's job without the optional packages.
 */
class ConcreteTokenUser extends ConcreteVerifiableUser
{
    use HasApiTokens;
    use TwoFactorAuthenticatable;

    /**
     * @return HasMany<PushDevice, $this>
     */
    public function pushDevices(): HasMany
    {
        return $this->hasMany(PushDevice::class, 'user_id');
    }
}
