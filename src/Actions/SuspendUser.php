<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\WritesSuspensions;
use AnilcanCakir\MagicStarter\Contracts\SuspendsUsers;
use AnilcanCakir\MagicStarter\Events\UserSuspended;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use AnilcanCakir\MagicStarter\Support\Suspensions\SuspensionReasons;
use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Default action for suspending an account.
 *
 * No token is revoked: the account has to reach the routes that stay open, and a token could be
 * replaced by signing in again anyway.
 */
class SuspendUser implements SuspendsUsers
{
    use WritesSuspensions;

    /**
     * The longest internal note, in characters.
     */
    public const MAX_NOTE_LENGTH = 2000;

    public function suspend(Authenticatable $actor, Authenticatable $user, array $input): void
    {
        // 1. Refuse the actor's own account and anything that is no reason or no future date.
        $this->refuseOwnAccount($actor, $user, (string) Lang::get('magic-starter::suspensions.refusals.own_account'));

        $reason = $input['reason'] ?? null;

        $validated = Validator::make([
            ...$input,
            'reason' => $reason instanceof BackedEnum ? $reason->value : $reason,
        ], [
            'reason' => ['required', Rule::in(array_keys(SuspensionReasons::options()))],
            'until' => ['nullable', 'date', 'after:now', 'before:9999-12-31'],
            'note' => ['nullable', 'string', 'max:' . self::MAX_NOTE_LENGTH],
        ])->validate();

        $until = Arr::get($validated, 'until');

        // 2. A suspension that runs keeps the moment it began.
        $this->writeSuspension($user, static fn (Model $locked): array => [
            'suspended_at' => Suspension::of($locked) === null
                ? Carbon::now()
                : $locked->getAttributes()['suspended_at'],
            'suspended_until' => filled($until)
                ? Carbon::parse($until)->setTimezone((string) config('app.timezone'))
                : null,
            'suspension_reason' => (string) $validated['reason'],
            'suspension_note' => Arr::get($validated, 'note'),
        ]);

        Event::dispatch(new UserSuspended($user, $actor));
    }
}
