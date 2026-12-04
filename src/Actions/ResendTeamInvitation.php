<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\ResendsTeamInvitations;
use AnilcanCakir\MagicStarter\Notifications\TeamInvitationNotification;
use AnilcanCakir\MagicStarter\Support\MailLocale;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Default action for sending a pending team invitation again.
 */
class ResendTeamInvitation implements ResendsTeamInvitations
{
    /**
     * Restart the invitation's expiry window and mail it again.
     *
     * The window restarts from now, not from the old `expires_at`: an
     * invitation resent after it lapsed would otherwise go out already expired.
     *
     * @param  Authenticatable  $actor  The user resending the invitation.
     */
    public function resend(Authenticatable $actor, Model $invitation): void
    {
        // A new token with every send: a sign-up through it verifies the invited address, so a token
        // anyone else ever held (releases before 1.1.0 answered it to the team's managers) stops working.
        $invitation->forceFill([
            'token' => Str::random(32),
            'expires_at' => now()->addDays((int) config('magic-starter.invitation_expiry_days', 7)),
        ])->save();

        Notification::route('mail', $invitation->getAttribute('email'))->notify(
            (new TeamInvitationNotification($invitation))->locale(MailLocale::for($actor)),
        );
    }
}
