<?php

namespace AnilcanCakir\MagicStarter\Filament\Concerns;

use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use Filament\Panel;

/**
 * Panel access for the user model: the gate in front of every admin write.
 *
 * The consuming user model implements `Filament\Models\Contracts\FilamentUser`
 * and uses this trait. Access fails closed: a panel without the plugin, a
 * suspended account, a guest, an empty or absent allowlist, an empty address
 * and an unverified address all deny. A plugin `authorizeUsing()` callback
 * replaces every check after it, the guest refusal included.
 *
 * A guest is refused by name, because neither of the other checks keeps one
 * out: `hasVerifiedEmail()` is true for any guest (the starter's
 * MustVerifyEmail trait), and a guest can set any address, an allowlisted one
 * included, through the profile endpoint.
 *
 * @property ?string $email
 */
trait AuthorizesAdminPanel
{
    public function canAccessPanel(Panel $panel): bool
    {
        // 1. Answer only for a panel this package mounted. Another panel must
        //    state its own rule rather than inherit admin semantics.
        if (! $panel->hasPlugin(MagicStarterPlugin::ID)) {
            return false;
        }

        // 2. A suspended member of staff, whatever the application rule says:
        //    the panel is where a suspension is lifted.
        if (Suspension::of($this) !== null) {
            return false;
        }

        // 3. An application rule replaces the allowlist entirely.
        /** @var MagicStarterPlugin $plugin */
        $plugin = $panel->getPlugin(MagicStarterPlugin::ID);

        if ($callback = $plugin->getAuthorizeUsing()) {
            return $callback($this, $panel) === true;
        }

        // 4. A guest, whatever address it holds.
        if (method_exists($this, 'isGuest') && $this->isGuest()) {
            return false;
        }

        // 5. The candidate address, normalised on this side. An empty one is
        //    refused so it can never meet an empty allowlist entry.
        $email = mb_strtolower(trim((string) $this->email));

        if ($email === '') {
            return false;
        }

        // 6. Allowlist membership, both sides normalised: the config value may
        //    arrive raw from a hand edit. An empty list admits nobody.
        $allowlist = array_map(
            static fn (mixed $entry): string => mb_strtolower(trim((string) $entry)),
            (array) config('magic-starter.admin.emails', []),
        );

        if (! in_array($email, $allowlist, true)) {
            return false;
        }

        // 7. A verified address.
        return $this->hasVerifiedEmail();
    }
}
