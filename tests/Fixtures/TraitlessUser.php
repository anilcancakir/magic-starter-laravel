<?php

namespace AnilcanCakir\MagicStarter\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An application's user model that forgot the package's traits.
 */
class TraitlessUser extends Model
{
    use HasUuids;

    protected $table = 'users';

    protected $guarded = [];
}
