<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One change to a switch: who made it, when, and the state before and after.
 *
 * Written in the same transaction as the change and never edited. `changed_by` is nulled when
 * the staff account is deleted, so the row outlives it. Both states carry the shape
 * {@see RemoteSwitchRule::toArray()} answers.
 *
 * @property string|int $id
 * @property string $key
 * @property string|int|null $changed_by
 * @property array<string, mixed> $old_state
 * @property array<string, mixed> $new_state
 * @property Carbon|null $created_at
 * @property-read Model|null $actor
 */
class RemoteSwitchChange extends Model
{
    use ConditionallyUsesUuids;

    public const UPDATED_AT = null;

    protected $table = 'remote_switch_changes';

    /** @var list<string> */
    protected $fillable = [
        'key',
        'changed_by',
        'old_state',
        'new_state',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'old_state' => 'array',
            'new_state' => 'array',
        ];
    }

    /**
     * The staff user who made the change, or null once that user was deleted.
     *
     * @return BelongsTo<Model, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(MagicStarter::userModel(), 'changed_by');
    }
}
