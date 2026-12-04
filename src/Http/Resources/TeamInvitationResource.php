<?php

namespace AnilcanCakir\MagicStarter\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TeamInvitationResource extends JsonResource
{
    /**
     * Transform the team invitation into an array.
     *
     * The acceptance token stays out: it reaches only the invited mailbox, and
     * a sign-up through it verifies that address, so an inviter who could read
     * it could create a verified account on any address they invite.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'team_id' => $this->team_id,
            'email' => $this->email,
            'role' => $this->role,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
