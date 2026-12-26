<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One registration waiting for its address to be proven.
 *
 * Nothing is fillable: every column is set by the package with `forceFill`, and `$hidden` keeps the secrets and what
 * the person sent out of every serialisation.
 *
 * @property string|int $id
 * @property string $email Lower-cased.
 * @property string|null $handle_hash Null once the handle is spent or ended.
 * @property string|null $link_hash Null when no link opens this sign-up.
 * @property string|null $password The hash of the password the registration chose.
 * @property array<string, mixed>|null $input The other validated fields of the registration.
 * @property string|int|null $user_id The account the proof created; null until then.
 * @property string|null $stamp The account's sign-in stamp when it was created.
 * @property string|null $reset_hash
 * @property Carbon|null $reset_expires_at
 * @property Carbon|null $completed_at
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PendingSignUp extends Model
{
    use ConditionallyUsesUuids;

    /**
     * @var list<string>
     */
    protected $hidden = [
        'handle_hash',
        'link_hash',
        'password',
        'input',
        'stamp',
        'reset_hash',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'input' => 'array',
            'reset_expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }
}
