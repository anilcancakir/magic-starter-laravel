<?php

namespace AnilcanCakir\MagicStarter\Actions\Concerns;

use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The rule and the write that suspending and lifting share.
 */
trait WritesSuspensions
{
    /**
     * Compared as models and not by key, because an app may keep its staff in a table of their own.
     *
     * @throws ValidationException When the actor is the user.
     */
    protected function refuseOwnAccount(Authenticatable $actor, Authenticatable $user, string $message): void
    {
        if ($actor instanceof Model && $user instanceof Model && $actor->is($user)) {
            throw ValidationException::withMessages(['user' => $message]);
        }
    }

    /**
     * Write the suspension columns on the locked row, so two staff changing one account are applied
     * one after the other, and copy them onto `$user`, whose other attributes may be stale.
     *
     * @param  Closure(Model): (array<string, mixed>|null)  $columns  Given the locked row; null writes nothing.
     * @return bool Whether anything was written.
     *
     * @throws ModelNotFoundException When the account was deleted since.
     */
    protected function writeSuspension(Authenticatable $user, Closure $columns): bool
    {
        $locked = DB::transaction(static function () use ($user, $columns): ?Model {
            $locked = MagicStarter::userModel()::query()
                ->whereKey($user->getAuthIdentifier())
                ->lockForUpdate()
                ->firstOrFail();
            $values = $columns($locked);

            if ($values === null) {
                return null;
            }

            $locked->forceFill($values)->save();

            return $locked;
        });

        if ($locked === null) {
            return false;
        }

        if ($user instanceof Model) {
            $user->setRawAttributes([
                ...$user->getAttributes(),
                ...Arr::only($locked->getAttributes(), Suspension::COLUMNS),
            ]);
            $user->syncOriginalAttributes(Suspension::COLUMNS);
        }

        return true;
    }
}
