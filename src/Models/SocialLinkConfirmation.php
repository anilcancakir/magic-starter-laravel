<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One provider identity waiting for the mailbox owner of an account to confirm it.
 *
 * Nothing is fillable: every column is set by the package with `forceFill`, and `$hidden` keeps the secrets and the
 * address out of every serialisation.
 *
 * @property string|int $id
 * @property string|int $user_id
 * @property string $provider
 * @property string $provider_user_id
 * @property string|null $tenant_id
 * @property string $email Lower-cased; the provider verified it and the account held it.
 * @property string|null $client_id
 * @property string|null $refresh_token Apple's grant, encrypted at rest.
 * @property string|null $handle_hash Null once the handle is spent.
 * @property string|null $link_hash Null when no link opens this confirmation.
 * @property string $stamp The account's password and sign-in stamp when the confirmation was asked for.
 * @property Carbon|null $confirmed_at
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SocialLinkConfirmation extends Model
{
    use ConditionallyUsesUuids;

    /**
     * @var list<string>
     */
    protected $hidden = [
        'email',
        'refresh_token',
        'handle_hash',
        'link_hash',
        'stamp',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'refresh_token' => 'encrypted',
            'confirmed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }
}
