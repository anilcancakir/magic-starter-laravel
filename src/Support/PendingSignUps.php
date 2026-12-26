<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\PendingSignUp;
use AnilcanCakir\MagicStarter\Notifications\PendingSignUpNotification;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The registrations waiting for their address to be proven: starting one, finding it by its secrets and mailing it.
 *
 * A free and a used address are given the same work, so the request that started one cannot be told from the other:
 * only the mail differs, and it is queued.
 */
class PendingSignUps
{
    /**
     * The route the mailed link is answered by.
     */
    public const LINK_ROUTE = 'magic-starter.pending-sign-up.verify';

    /**
     * The resend route, whose limiter reads the address from the sign-up and never from the request.
     */
    public const RESEND_ROUTE = 'magic-starter.pending-sign-up.resend';

    public const DEFAULT_EXPIRES_MINUTES = 1440;

    /**
     * Hold a validated registration and mail its address.
     *
     * @param  array<string, mixed>  $input  The validated registration, with a lower-cased `email`.
     * @return array{PendingSignUp, string} The sign-up and its handle, which is stored as a hash alone.
     */
    public function start(#[SensitiveParameter] array $input, Request $request): array
    {
        $handle = Str::random(64);
        $signUp = new PendingSignUp;
        $signUp->forceFill([
            'email' => $input['email'],
            'handle_hash' => self::hash('handle', $handle),
            'link_hash' => null,
            'password' => Hash::make($input['password']),
            'input' => $this->kept($input, $request),
            'user_id' => null,
            'stamp' => null,
            'reset_hash' => null,
            'reset_expires_at' => null,
            'completed_at' => null,
            'expires_at' => Carbon::now()->startOfSecond()->addMinutes(self::expiresMinutes()),
        ]);

        $signUp->save();
        $this->mail($signUp);

        return [$signUp, $handle];
    }

    /**
     * The sign-up a handle belongs to, while it has not expired.
     */
    public function find(#[SensitiveParameter] string $handle): ?PendingSignUp
    {
        $hash = self::hash('handle', $handle);
        $signUp = self::live()->where('handle_hash', $hash)->first();

        return $signUp !== null && hash_equals((string) $signUp->handle_hash, $hash) ? $signUp : null;
    }

    /**
     * Mail the sign-up again, to another address when one is given; a mail sent before stops working.
     *
     * The expiry stays where the registration put it.
     *
     * @return PendingSignUp|null Null when the handle names no sign-up that still waits.
     */
    public function resend(#[SensitiveParameter] string $handle, ?string $email = null): ?PendingSignUp
    {
        $found = $this->find($handle);

        if ($found === null) {
            return null;
        }

        // Locked, so a proof that runs now is either seen here or waits for the new address.
        $signUp = DB::transaction(function () use ($found, $email): ?PendingSignUp {
            $locked = self::live()->whereKey($found->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->completed_at !== null || $locked->handle_hash === null) {
                return null;
            }

            if ($email !== null && $email !== $locked->email) {
                $locked->forceFill([
                    'email' => $email,
                    'reset_hash' => null,
                    'reset_expires_at' => null,
                ])->save();
            }

            return $locked;
        });

        if ($signUp !== null) {
            $this->mail($signUp);
        }

        return $signUp;
    }

    /**
     * The work of `forgot-password` with the feature on, run after the response so that every address is answered
     * alike: the account's reset link, or the one that completes a sign-up still waiting for the address.
     *
     * @param  array<string, mixed>  $credentials  The validated request, with a lower-cased `email`.
     */
    public function sendResetLink(array $credentials): void
    {
        if (Password::sendResetLink($credentials) === Password::INVALID_USER) {
            $this->offerReset((string) $credentials['email'], Str::random(64));
        }
    }

    /**
     * Mail a reset link that completes the newest sign-up of an address that has no account.
     */
    private function offerReset(string $email, #[SensitiveParameter] string $token): void
    {
        $signUp = self::of($email, self::live()->whereNull('completed_at')->latest()->orderByDesc('id'))->first();

        if ($signUp === null || self::isUsed($email)) {
            return;
        }

        if (! $this->mayMailReset($email)) {
            return;
        }

        $minutes = (int) config('auth.passwords.' . config('auth.defaults.passwords') . '.expire', 60);

        $expiresAt = Carbon::now()->addMinutes($minutes)->min($signUp->expires_at);
        $signUp->forceFill([
            'reset_hash' => self::resetHash($signUp, $token),
            'reset_expires_at' => $expiresAt,
        ])->save();

        $this->send($signUp, new PendingSignUpNotification(
            reset: PasswordResetUrl::to($email, $token),
            minutes: self::minutesUntil($expiresAt),
        ));
    }

    /**
     * The sign-up of the address a reset token completes, or null.
     */
    public function findByReset(string $email, #[SensitiveParameter] string $token): ?PendingSignUp
    {
        $waiting = self::live()
            ->whereNull('completed_at')
            ->whereNotNull('reset_hash')
            ->where('reset_expires_at', '>', Carbon::now());

        return self::of($email, $waiting)
            ->first(fn (PendingSignUp $signUp): bool => hash_equals(
                (string) $signUp->reset_hash,
                self::resetHash($signUp, $token),
            ));
    }

    /**
     * End every handle, link and reset of an address, once its owner proved it some other way.
     */
    public function end(string $email): void
    {
        $rows = self::of($email, self::live());

        PendingSignUp::query()->whereKey($rows->modelKeys())->update([
            'handle_hash' => null,
            'link_hash' => null,
            'reset_hash' => null,
            'reset_expires_at' => null,
        ]);
    }

    /**
     * What the handle's session is tied to: the account's sign-in stamp and its password, so a password changed by
     * any path ends the handle, also where nothing rotates the remember token.
     */
    public static function stampOf(Authenticatable $user): string
    {
        return self::hash('stamp', SignInStamp::of($user) . '|' . $user->getAuthPassword());
    }

    /**
     * Sign-ups that have not expired.
     *
     * @return Builder<PendingSignUp>
     */
    public static function live(): Builder
    {
        return PendingSignUp::query()->where('expires_at', '>', Carbon::now());
    }

    /**
     * The sign-ups of exactly this address. The database decides what it calls equal, and MySQL's default collation
     * finds `gmàil.com` under `gmail.com`: a proof of one must not act on the other.
     *
     * @param  Builder<PendingSignUp>  $query
     * @return Collection<int, PendingSignUp>
     */
    public static function of(string $email, Builder $query): Collection
    {
        return $query->where('email', $email)
            ->get()
            ->filter(fn (PendingSignUp $signUp): bool => $signUp->email === $email)
            ->values();
    }

    /**
     * Whether an account holds the address, by what the unique index would refuse: soft-deleted rows count.
     */
    public static function isUsed(string $email): bool
    {
        return MagicStarter::userModel()::query()
            ->withoutGlobalScopes()
            ->where('email', $email)
            ->exists();
    }

    /**
     * Whether the link's token is the one last mailed for this sign-up.
     */
    public static function isLinkOf(PendingSignUp $signUp, #[SensitiveParameter] string $token): bool
    {
        return $signUp->link_hash !== null
            && hash_equals($signUp->link_hash, self::linkHash($signUp, $token));
    }

    public static function expiresMinutes(): int
    {
        // Read with a default: a config published before this block has no such key.
        return max(1, (int) config('magic-starter.pending_sign_up.expires_minutes', self::DEFAULT_EXPIRES_MINUTES));
    }

    /**
     * Give the address its mail: the link that proves it, or the notice when an account holds it already.
     */
    private function mail(PendingSignUp $signUp): void
    {
        $token = Str::random(40);
        $hash = self::linkHash($signUp, $token);
        $isUsed = self::isUsed($signUp->email);

        // By query, so the write runs for a used address too, where the value does not change.
        $signUp->newQuery()->whereKey($signUp->getKey())->update([
            'link_hash' => $isUsed ? null : $hash,
        ]);

        $this->send($signUp, new PendingSignUpNotification(
            link: $isUsed ? null : VerificationUrl::signUp($signUp->getKey(), $token, $signUp->expires_at),
            minutes: self::minutesUntil($signUp->expires_at),
        ));
    }

    /**
     * The broker throttles the reset mails of an account and knows nothing of a sign-up: one mail per the broker's
     * throttle, and no more a day than one address is sent otherwise.
     */
    private function mayMailReset(string $email): bool
    {
        $throttle = (int) config('auth.passwords.' . config('auth.defaults.passwords') . '.throttle', 60);
        $perDay = (int) config('magic-starter.pending_sign_up.mails_per_address_per_day', 10);
        $day = 'magic-starter:pending-sign-up-reset:' . KeyedHash::of($email);
        $recent = "{$day}:recent";

        if (($throttle > 0 && RateLimiter::tooManyAttempts($recent, 1)) || RateLimiter::tooManyAttempts($day, $perDay)) {
            return false;
        }

        RateLimiter::hit($recent, $throttle);
        RateLimiter::hit($day, 86400);

        return true;
    }

    private function send(PendingSignUp $signUp, PendingSignUpNotification $notification): void
    {
        Notification::route('mail', $signUp->email)
            ->notify($notification->locale($signUp->input['locale'] ?? app()->getLocale()));
    }

    /**
     * What the account is created with later: everything but the secrets and the address.
     *
     * The language and the timezone are read off this request, since the one that proves the address may come from
     * another device.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function kept(#[SensitiveParameter] array $input, Request $request): array
    {
        $kept = Arr::except($input, ['email', 'password', 'password_confirmation', 'invitation']);

        if (Features::hasExtendedProfileFeatures()) {
            $kept['locale'] ??= RequestLocaleDetector::detectLocale($request);
        }

        if (Features::hasTimezoneOrExtendedProfileFeatures()) {
            $kept['timezone'] ??= RequestLocaleDetector::detectTimezone($request);
        }

        return $kept;
    }

    /**
     * Any date: an application with `Date::use(CarbonImmutable::class)` casts the column to that.
     */
    private static function minutesUntil(CarbonInterface $expiresAt): int
    {
        return (int) ceil(Carbon::now()->diffInMinutes($expiresAt));
    }

    private static function linkHash(PendingSignUp $signUp, #[SensitiveParameter] string $token): string
    {
        return self::hash('link', $signUp->getKey() . '|' . $signUp->email . '|' . $token);
    }

    private static function resetHash(PendingSignUp $signUp, #[SensitiveParameter] string $token): string
    {
        return self::hash('reset', $signUp->getKey() . '|' . $signUp->email . '|' . $token);
    }

    private static function hash(string $purpose, #[SensitiveParameter] string $value): string
    {
        return KeyedHash::of("pending-sign-up-{$purpose}|{$value}");
    }
}
