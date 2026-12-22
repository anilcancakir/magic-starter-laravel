<?php

namespace AnilcanCakir\MagicStarter\Actions\Concerns;

use AnilcanCakir\MagicStarter\Events\GuestConverted;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Event;

/**
 * Turns a guest that gained an address and a password into a registered account.
 *
 * Whichever of the two is saved last completes the pair, so every action that
 * writes one of them asks.
 */
trait PromotesGuests
{
    /**
     * Promote the user when it is a guest with a password and an email or phone.
     *
     * The device id is released rather than kept. It is an anonymous session key
     * that POST auth/guest accepts with no credential beside it, so an account
     * that has stopped being anonymous must stop answering to it: otherwise the
     * identifier is a password equivalent for a row that now holds an email, a
     * phone and whatever the consumer stores against it. The account reaches
     * itself through its own credentials from here.
     *
     * forceFill rather than update() because neither column is in the published
     * User stub's $fillable (making is_guest mass-assignable would let a crafted
     * payload flag any account as a guest), and mass assignment drops a guarded
     * attribute without erroring, so the promotion never landed on a real install.
     *
     * @param  Authenticatable|null  $user  The user as just saved; null when the row is gone.
     */
    private function promoteQualifyingGuest(?Authenticatable $user): void
    {
        if ($user === null || ! (bool) ($user->is_guest ?? false)) {
            return;
        }

        if ((empty($user->email) && empty($user->phone)) || empty($user->password)) {
            return;
        }

        $promoted = $user->forceFill([
            'is_guest' => false,
            'device_id' => null,
        ])->save();

        // A model event can stop the save, and then the row is a guest still.
        if ($promoted) {
            Event::dispatch(new GuestConverted($user));
        }
    }
}
