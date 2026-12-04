<?php

namespace AnilcanCakir\MagicStarter\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a person holding an invitation link may see before they sign in.
 *
 * Served to anyone who holds the token, so it names only what the invitation
 * already told its recipient: the team's name, the role and the address it
 * was sent to. The token, the team's key, its members and the inviter's
 * address stay out. `inviter` is always null: an invitation records no
 * inviter, and the key is kept so a client can read one once it does.
 */
class TeamInvitationPreviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'team' => [
                'name' => $this->team->name,
            ],
            'inviter' => null,
            'email' => $this->email,
            'role' => $this->role,
            'expires_at' => $this->expires_at?->toIso8601String(),
        ];
    }
}
