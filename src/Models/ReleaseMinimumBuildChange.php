<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Enums\ReleasePlatform;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One change of a platform's minimum supported build, appended and never updated.
 *
 * `old` is what clients read before the change, from the stored row or from config.
 *
 * @property string|int $id
 * @property ReleasePlatform $platform
 * @property int|null $old
 * @property int|null $new
 * @property string|int|null $changed_by
 * @property Carbon|null $created_at
 */
class ReleaseMinimumBuildChange extends Model
{
    use ConditionallyUsesUuids;

    public const UPDATED_AT = null;

    protected $table = 'release_minimum_build_changes';

    /** @var list<string> */
    protected $fillable = [
        'platform',
        'old',
        'new',
        'changed_by',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => ReleasePlatform::class,
            'old' => 'integer',
            'new' => 'integer',
        ];
    }
}
