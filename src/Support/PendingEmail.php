<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The address an account asked to move to and has not proven yet, as the `pending_email*` columns of `users` hold it.
 *
 * The columns are read raw and written with `forceFill`, so the user model needs no cast and no `$fillable` entry.
 * Nothing here saves or locks: a caller that decides on what it reads holds the row's lock.
 */
final class PendingEmail
{
    public const CODE_SECONDS = 900;

    public const LINK_SECONDS = 3600;

    /**
     * Whether the write that runs now saves a new address at once.
     */
    private static bool $savesAtOnce = false;

    /**
     * @param  string|null  $secret  The code or the link's token, known only to whoever just started the change.
     */
    private function __construct(
        public readonly string $address,
        public readonly Carbon $expiresAt,
        #[SensitiveParameter]
        public readonly ?string $secret = null,
    ) {}

    /**
     * Whether a new address has to wait for its proof in the write that runs now.
     */
    public static function isRequired(): bool
    {
        return Features::hasPendingEmailFeatures() && ! self::$savesAtOnce;
    }

    /**
     * Run a write that saves a new address at once, for staff who act on the account of somebody else.
     *
     * The person may have lost the old mailbox, and then has no session to enter a code in.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    public static function withoutProof(Closure $write): mixed
    {
        $before = self::$savesAtOnce;
        self::$savesAtOnce = true;

        try {
            return $write();
        } finally {
            self::$savesAtOnce = $before;
        }
    }

    /**
     * The change this user waits for, or null when there is none, it has expired or the feature is off.
     */
    public static function of(mixed $user): ?self
    {
        if (! Features::hasPendingEmailFeatures() || ! $user instanceof Model) {
            return null;
        }

        $attributes = $user->getAttributes();
        $address = (string) ($attributes['pending_email'] ?? '');
        $expiresAt = self::expiry($attributes);

        return $address === '' || $expiresAt === null ? null : new self($address, $expiresAt);
    }

    /**
     * Whether a sent `email` names another address than the account has; null and an empty string are no address.
     *
     * The limiters, the request and the action all ask here, so none asks for a proof or counts an attempt where
     * another sees no change. A value that is no string is a change, which the validation then refuses.
     */
    public static function changes(Authenticatable $user, mixed $sent): bool
    {
        $sent ??= '';

        return ! is_string($sent) || self::normalise($sent) !== self::normalise((string) ($user->email ?? ''));
    }

    /**
     * An address as it is stored and compared.
     */
    public static function normalise(string $address): string
    {
        return Str::lower(trim($address));
    }

    /**
     * Put a new change on the user in place of any other, whose code or link is dead with it. The caller saves.
     */
    public static function start(Model $user, string $address): self
    {
        $byCode = Features::hasEmailOtpFeatures();
        $secret = $byCode
            ? str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT)
            : Str::random(40);
        $expiresAt = Carbon::now()->startOfSecond()->addSeconds($byCode ? self::CODE_SECONDS : self::LINK_SECONDS);

        $user->forceFill([
            'pending_email' => $address,
            'pending_email_secret' => self::hash($user, $address, $secret),
            'pending_email_guesses' => 0,
            'pending_email_expires_at' => $user->fromDateTime($expiresAt),
        ]);

        return new self($address, $expiresAt, $secret);
    }

    /**
     * Drop the change with its code or link. The caller saves; nothing happens with the feature off.
     */
    public static function clear(Model $user): void
    {
        if (! Features::hasPendingEmailFeatures()) {
            return;
        }

        $user->forceFill([
            'pending_email' => null,
            'pending_email_secret' => null,
            'pending_email_guesses' => 0,
            'pending_email_expires_at' => null,
        ]);
    }

    /**
     * End the change but keep the link's hash until it expires, for {@see self::wasProvenBy()}. The caller saves.
     */
    public static function settle(Model $user): void
    {
        $user->forceFill([
            'pending_email' => null,
        ]);
    }

    /**
     * Count one guess at the code on the locked row, and return how many there are now.
     *
     * Past the model on purpose: a guess is no change of the account, so it fires no event and leaves `updated_at`.
     */
    public static function countGuess(Model $locked): int
    {
        $guesses = (int) ($locked->getAttributes()['pending_email_guesses'] ?? 0) + 1;

        $locked->newQueryWithoutScopes()
            ->whereKey($locked->getKey())
            ->toBase()
            ->increment('pending_email_guesses');

        $locked->forceFill([
            'pending_email_guesses' => $guesses,
        ])->syncOriginalAttribute('pending_email_guesses');

        return $guesses;
    }

    /**
     * Whether another account holds the address, by what the unique index would refuse: soft-deleted rows count.
     */
    public static function isUsed(Authenticatable $user, string $address): bool
    {
        return MagicStarter::userModel()::query()
            ->withoutGlobalScopes()
            ->where('email', $address)
            ->whereKeyNot($user->getAuthIdentifier())
            ->exists();
    }

    /**
     * Whether the code or the link's token is the one of the change this user waits for.
     */
    public function isProvenBy(Model $user, #[SensitiveParameter] string $secret): bool
    {
        return self::matches($user, $this->address, $secret);
    }

    /**
     * Whether the link's token already gave the account the address it has now, and has not expired since.
     */
    public static function wasProvenBy(Model $user, #[SensitiveParameter] string $secret): bool
    {
        $attributes = $user->getAttributes();

        return Features::hasPendingEmailFeatures()
            && ($attributes['pending_email'] ?? null) === null
            && self::expiry($attributes) !== null
            && self::matches($user, (string) ($attributes['email'] ?? ''), $secret);
    }

    private static function matches(Model $user, string $address, #[SensitiveParameter] string $secret): bool
    {
        return hash_equals(
            (string) ($user->getAttributes()['pending_email_secret'] ?? ''),
            self::hash($user, $address, $secret),
        );
    }

    /**
     * Bound to the account and the address, so a secret proves nothing about another of either.
     */
    private static function hash(Model $user, string $address, #[SensitiveParameter] string $secret): string
    {
        return KeyedHash::of(implode('|', [
            'pending-email',
            $user->getKey(),
            $address,
            $secret,
        ]));
    }

    /**
     * The stored expiry while it is still ahead, else null.
     *
     * @param  array<string, mixed>  $attributes
     */
    private static function expiry(array $attributes): ?Carbon
    {
        $stored = $attributes['pending_email_expires_at'] ?? null;
        $expiresAt = $stored === null ? null : Carbon::parse($stored);

        return $expiresAt?->isFuture() === true ? $expiresAt : null;
    }
}
