<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Enums\ReleasePlatform;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The minimum supported build staff set for one platform; it wins over the config value.
 *
 * A null `build` is a stored "no minimum", not an absent value.
 *
 * @property string|int $id
 * @property ReleasePlatform $platform
 * @property int|null $build
 * @property string|int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ReleaseMinimumBuild extends Model
{
    use ConditionallyUsesUuids;

    protected $table = 'release_minimum_builds';

    /** @var list<string> */
    protected $fillable = [
        'platform',
        'build',
        'updated_by',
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
            'build' => 'integer',
        ];
    }
}
