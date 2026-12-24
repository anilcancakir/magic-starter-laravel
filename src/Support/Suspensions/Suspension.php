<?php

namespace AnilcanCakir\MagicStarter\Support\Suspensions;

use AnilcanCakir\MagicStarter\Contracts\SuspendsUsers;
use AnilcanCakir\MagicStarter\Features;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The suspension an account is under right now, worked out on each read: `suspended_at` is set and
 * `suspended_until` is empty or still ahead. That is why one ends by itself without a job.
 *
 * It carries no internal note, so nothing built from it can publish one.
 */
final readonly class Suspension
{
    /**
     * The columns of `users` a suspension is stored in.
     */
    public const COLUMNS = [
        'suspended_at',
        'suspended_until',
        'suspension_reason',
        'suspension_note',
    ];

    /**
     * @param  string|null  $reason  The stored value, sent as it is even when the enum no longer has it. Null only
     *                               for a row written past {@see SuspendsUsers}.
     * @param  Carbon|null  $until  Null for a suspension without an end.
     */
    private function __construct(
        public ?string $reason,
        public ?Carbon $until,
    ) {}

    /**
     * The suspension of this user, or null when there is none or the feature is off.
     *
     * Reads the raw attributes, so a users table without the columns reads as not suspended and the
     * user model needs no cast.
     */
    public static function of(mixed $user): ?self
    {
        if (! Features::hasSuspensionFeatures() || ! $user instanceof Model) {
            return null;
        }

        $attributes = $user->getAttributes();

        if (($attributes['suspended_at'] ?? null) === null) {
            return null;
        }

        $until = $attributes['suspended_until'] ?? null;
        $until = $until === null ? null : Carbon::parse($until);

        if ($until !== null && ! $until->isFuture()) {
            return null;
        }

        $reason = $attributes['suspension_reason'] ?? null;

        return new self($reason === null ? null : (string) $reason, $until);
    }

    /**
     * Narrow a query on users to the ones suspended now.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereSuspended(Builder $query): Builder
    {
        return $query
            ->whereNotNull('suspended_at')
            ->where(static fn (Builder $open): Builder => $open
                ->whereNull('suspended_until')
                ->orWhere('suspended_until', '>', Carbon::now()));
    }

    /**
     * Narrow a query on users to the ones not suspended now, those whose suspension has ended included.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereNotSuspended(Builder $query): Builder
    {
        return $query->where(static fn (Builder $free): Builder => $free
            ->whereNull('suspended_at')
            ->orWhere('suspended_until', '<=', Carbon::now()));
    }

    /**
     * The reason as staff read it, or its bare value once the enum no longer has it.
     */
    public function label(): string
    {
        return SuspensionReasons::find($this->reason)?->label()
            ?? $this->reason
            ?? (string) __('magic-starter::admin_users.columns.suspension');
    }

    /**
     * The sentence the person is given, in the current locale.
     */
    public function message(): string
    {
        return SuspensionReasons::find($this->reason)?->message()
            ?? (string) __('magic-starter::suspensions.suspended');
    }

    /**
     * What the account may know about its own suspension, the same in a refusal and in `GET auth/user`.
     *
     * @return array{reason: string|null, message: string, until: string|null, appeal_url: string|null}
     */
    public function toArray(): array
    {
        $appealUrl = config('magic-starter.suspensions.appeal_url');

        return [
            'reason' => $this->reason,
            'message' => $this->message(),
            'until' => $this->until?->toIso8601ZuluString(),
            'appeal_url' => filled($appealUrl) ? (string) $appealUrl : null,
        ];
    }
}
