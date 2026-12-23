<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources;

use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Closure;
use Filament\Resources\Resource;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;
use UnitEnum;

/**
 * Base for every resource the plugin mounts.
 *
 * - The model is resolved at call time through {@see resolveModel()}: the
 *   starter's models are swappable through `MagicStarter::use*Model()`, which a
 *   static `$model` frozen at class load would miss.
 * - Never auto-discovered: the plugin decides what is mounted, under its gates.
 * - Policies are skipped: panel access is the gate, and the explicit refusals
 *   (deleting an owner, a last admin) live in the resources and the contracts.
 * - A record id in the url that the model's key column cannot hold binds to nothing, which
 *   Filament answers as a 404: PostgreSQL refuses to compare a uuid or a bigint column with
 *   such a text (SQLSTATE 22P02, 22003) and the panel would answer 500.
 * - Writes leave through {@see updateRecordUsing()} and {@see createRecordUsing()},
 *   which call the package contracts rather than `Model::update()`.
 *
 * @extends resource<Model>
 */
abstract class MagicStarterResource extends Resource
{
    protected static bool $isDiscovered = false;

    /**
     * The model class as configured right now, such as `MagicStarter::userModel()`.
     *
     * @return class-string<Model>
     */
    abstract protected static function resolveModel(): string;

    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return static::resolveModel();
    }

    /**
     * Fixed rather than read from `$shouldSkipAuthorization`: the property is
     * shared static state, and one `skipAuthorization(false)` call would turn
     * policy lookups back on for every package resource at once.
     */
    public static function shouldSkipAuthorization(): bool
    {
        return true;
    }

    /**
     * Answers null without a query when the model keys on uuids or integers and the id is not one.
     */
    public static function resolveRecordRouteBinding(int|string $key, ?Closure $modifyQuery = null): ?Model
    {
        if (static::cannotBeUuidKey($key) || static::cannotBeIntegerKey($key)) {
            return null;
        }

        return parent::resolveRecordRouteBinding($key, $modifyQuery);
    }

    /**
     * The one group the application named for every package resource, else the
     * resource's own ({@see \AnilcanCakir\MagicStarter\Filament\AdminNavigationGroup}).
     */
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return MagicStarterPlugin::get()->getNavigationGroup() ?? static::$navigationGroup;
    }

    /**
     * Persist an edit through the package contract that owns it.
     *
     * @param  array<string, mixed>  $data  The validated form state.
     *
     * @throws LogicException when the resource has no edit page to reach this
     */
    public static function updateRecordUsing(Model $record, array $data, Authenticatable $actor): Model
    {
        throw new LogicException('[' . static::class . '] does not support editing records.');
    }

    /**
     * Create a record through the package contract that owns it.
     *
     * @param  array<string, mixed>  $data  The validated form state.
     *
     * @throws LogicException when the resource has no create page to reach this
     */
    public static function createRecordUsing(array $data, Authenticatable $actor): Model
    {
        throw new LogicException('[' . static::class . '] does not support creating records.');
    }

    /**
     * Whether the id is looked up against a uuid primary key and is not a uuid.
     */
    protected static function cannotBeUuidKey(int|string $key): bool
    {
        return MigrationHelper::usesUuids()
            && static::bindsPackageKey(app(static::getModel()))
            && ! Str::isUuid((string) $key);
    }

    /**
     * Whether the id is looked up against an integer primary key and is not an integer a bigint can hold.
     */
    protected static function cannotBeIntegerKey(int|string $key): bool
    {
        $model = app(static::getModel());

        return ! MigrationHelper::usesUuids()
            && $model->getKeyType() === 'int'
            && static::bindsPackageKey($model)
            && filter_var($key, FILTER_VALIDATE_INT) === false;
    }

    /**
     * Whether the resource looks its records up by a primary key of the type the package configures.
     *
     * A host model that keys on something else, or a resource bound to another column, goes to the
     * database unjudged.
     */
    protected static function bindsPackageKey(Model $model): bool
    {
        return in_array(ConditionallyUsesUuids::class, class_uses_recursive($model), true)
            && (static::getRecordRouteKeyName() ?? $model->getRouteKeyName()) === $model->getKeyName();
    }
}
