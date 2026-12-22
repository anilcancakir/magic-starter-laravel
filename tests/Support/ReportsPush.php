<?php

namespace AnilcanCakir\MagicStarter\Tests\Support;

use AnilcanCakir\MagicStarter\Models\PushDevice;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A device of the user that reported it can be reached by push.
 */
trait ReportsPush
{
    protected function reportsPush(Authenticatable $user): void
    {
        $this->artisan('migrate', [
            '--path' => __DIR__ . '/../../database/migrations/create_push_devices_table.php',
            '--realpath' => true,
        ]);

        PushDevice::query()->forceCreate([
            'user_id' => $user->getAuthIdentifier(),
            'subscription_id' => 'subscription-' . $user->getAuthIdentifier(),
            'reachability' => 'on',
            'captured_at' => now(),
            'reported_at' => now(),
        ]);
    }
}
