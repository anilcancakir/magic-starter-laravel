<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * One change to an announcement: who made it, when, and what the notice said before and after.
 *
 * Written by {@see Announcement::recordChange()} in the same transaction as the change and never
 * edited. Both states carry the shape {@see Announcement::historyState()} answers.
 *
 * @property string|int $id
 * @property string|int $announcement_id
 * @property string|int|null $changed_by Null once the staff account was deleted.
 * @property array<string, mixed>|null $old_state Null when the notice was created.
 * @property array<string, mixed>|null $new_state Null when the notice was withdrawn.
 * @property Carbon|null $created_at
 * @property-read Model|null $actor
 */
class AnnouncementChange extends Model
{
    use ConditionallyUsesUuids;

    public const UPDATED_AT = null;

    protected $table = 'announcement_changes';

    /** @var list<string> */
    protected $fillable = [
        'announcement_id',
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
     * Whether the history migration has run. An application that upgraded without it saves
     * announcements as before and shows no history.
     */
    public static function tableExists(): bool
    {
        return Schema::hasTable((new self)->getTable());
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
