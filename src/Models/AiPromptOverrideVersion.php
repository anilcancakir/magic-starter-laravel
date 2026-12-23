<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Enums\AiPromptOverrideChange;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * One body an {@see AiPromptOverride} was saved with, kept when a later save
 * replaces it and when the override is deleted, or one removal of an override
 * with the body it had. Nothing prunes these rows.
 *
 * The save and the delete are the only writers and never update a row: restoring
 * a version is a save, which adds another one. `saved_by` is who made the change;
 * it is null once that user was deleted, and for a body that was saved before
 * versions were kept. `change` is null on an instance that was not read again and
 * before its migration has run; ask {@see self::isRemoval()}.
 *
 * @property string|int $id
 * @property string $key
 * @property string $body
 * @property string $default_hash
 * @property string|int|null $saved_by
 * @property AiPromptOverrideChange|null $change
 * @property Carbon|null $created_at
 * @property-read Model|null $savedBy
 */
class AiPromptOverrideVersion extends Model
{
    use ConditionallyUsesUuids;

    public const UPDATED_AT = null;

    protected $table = 'ai_prompt_override_versions';

    /** @var list<string> */
    protected $fillable = [
        'key',
        'body',
        'default_hash',
        'saved_by',
        'change',
        'created_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'change' => AiPromptOverrideChange::class,
        ];
    }

    /**
     * Whether the versions migration has run. An application that upgraded without it saves
     * overrides as before and lists no versions.
     */
    public static function tableExists(): bool
    {
        return Schema::hasTable((new self)->getTable());
    }

    /**
     * Whether the migration that tells a removal from a save has run. Until then a delete leaves none.
     */
    public static function recordsRemovals(): bool
    {
        return Schema::hasColumn((new self)->getTable(), 'change');
    }

    /**
     * Whether this row says that the override was removed, rather than saved.
     */
    public function isRemoval(): bool
    {
        return $this->change === AiPromptOverrideChange::REMOVED;
    }

    /**
     * The newest version of a key, whether or not the key has an override now; null with no version
     * and before the versions migration has run.
     *
     * An editor reads its id when it opens and hands it back as `loaded_version`.
     */
    public static function newestFor(string $key): ?self
    {
        return self::tableExists()
            ? (new AiPromptOverride)->forceFill(['key' => $key])->versions()->first()
            : null;
    }

    /**
     * The staff user who saved this body or removed the override, or null when nobody knows.
     *
     * @return BelongsTo<Model, $this>
     */
    public function savedBy(): BelongsTo
    {
        return $this->belongsTo(MagicStarter::userModel(), 'saved_by');
    }
}
