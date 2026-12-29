<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Contracts\ConnectsSocialAccounts;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\SocialLinkConfirmation;
use AnilcanCakir\MagicStarter\Notifications\SocialLinkConfirmationNotification;
use AnilcanCakir\MagicStarter\Social\SocialSignInRefused;
use AnilcanCakir\MagicStarter\Social\VerifiedIdentity;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The provider identities waiting for a mailbox owner: asking for one, finding it by its secrets and mailing it.
 *
 * One stands per account and provider identity. The handle goes to the device that signed in and the link to the
 * account's address, so neither alone opens a session.
 */
class SocialLinkConfirmations
{
    /**
     * The route of the mailed link, which only shows a page.
     */
    public const LINK_ROUTE = 'magic-starter.social-link.show';

    public const DEFAULT_EXPIRES_MINUTES = 60;

    public const DEFAULT_RESEND_WAIT_SECONDS = 60;

    /**
     * Open the confirmation of this account and identity, or hand the open one to this device, and mail the address
     * unless it was mailed a moment ago. The handle of an earlier device stops working.
     *
     * @return array{SocialLinkConfirmation, string} The confirmation and its handle, which is stored as a hash alone.
     *
     * @throws SocialSignInRefused `social_email_taken` when the account moved to another address meanwhile.
     * @throws AuthenticationException When the account was claimed or reset while this ran.
     */
    public function start(Model&Authenticatable $account, VerifiedIdentity $identity): array
    {
        $handle = Str::random(64);

        // Under the account's row lock, so two sign-ins of one identity share one row.
        [$confirmation, $token] = SignInStamp::guard(
            $account,
            function (Model&Authenticatable $locked) use ($identity, $handle): array {
                if (Str::lower((string) $locked->getAttribute('email')) !== $identity->email) {
                    throw new SocialSignInRefused('social_email_taken');
                }

                $confirmation = SocialLinkConfirmation::query()
                    ->where('user_id', $locked->getKey())
                    ->where('provider', $identity->provider)
                    ->where('provider_user_id', $identity->providerUserId)
                    ->lockForUpdate()
                    ->first() ?? new SocialLinkConfirmation;

                $isOpen = $confirmation->exists
                    && $confirmation->confirmed_at === null
                    && $confirmation->expires_at->isFuture()
                    && self::stands($confirmation, $locked);

                // A link mailed for an account that has changed since is never carried over.
                if (! $isOpen) {
                    $confirmation->forceFill([
                        'link_hash' => null,
                        'client_id' => null,
                        'refresh_token' => null,
                        'confirmed_at' => null,
                        'expires_at' => self::newExpiry(),
                    ]);
                }

                $confirmation->forceFill([
                    'user_id' => $locked->getKey(),
                    'provider' => $identity->provider,
                    'provider_user_id' => $identity->providerUserId,
                    'tenant_id' => $identity->tenantId,
                    'email' => $identity->email,
                    'handle_hash' => self::hash('handle', $handle),
                    'stamp' => self::stampOf($locked),
                ])->save();

                if (! $this->mayMail($confirmation)) {
                    return [$confirmation, null];
                }

                $confirmation->forceFill([
                    'expires_at' => self::newExpiry(),
                ]);

                return [$confirmation, $this->newLink($confirmation)];
            },
        );

        if ($token !== null) {
            $this->mail($confirmation, $token, $account);
        }

        return [$confirmation, $handle];
    }

    /**
     * The confirmation a handle belongs to, while it has not expired.
     */
    public function find(#[SensitiveParameter] string $handle): ?SocialLinkConfirmation
    {
        $hash = self::hash('handle', $handle);
        $confirmation = self::live()->where('handle_hash', $hash)->first();

        return $confirmation !== null && hash_equals((string) $confirmation->handle_hash, $hash)
            ? $confirmation
            : null;
    }

    /**
     * Give a confirmation a new handle, for the browser flow, where only the exchange reaches the device.
     *
     * @return array{SocialLinkConfirmation, string}|null Null when it expired, was dropped or its session was taken.
     */
    public function handOver(string $id): ?array
    {
        $handle = Str::random(64);
        $updated = self::live()
            ->whereKey($id)
            ->whereNotNull('handle_hash')
            ->update([
                'handle_hash' => self::hash('handle', $handle),
            ]);
        $confirmation = $updated === 1 ? self::live()->find($id) : null;

        return $confirmation === null ? null : [$confirmation, $handle];
    }

    /**
     * The unconfirmed confirmation a mailed link names, or null when the link opens nothing.
     */
    public function waiting(string $id, #[SensitiveParameter] string $token): ?SocialLinkConfirmation
    {
        if (! TeamKey::looksLikeOne($id)) {
            return null;
        }

        $confirmation = self::live()->whereNull('confirmed_at')->find($id);

        return $confirmation !== null && self::isLinkOf($confirmation, $token) ? $confirmation : null;
    }

    /**
     * Mail a new link, which replaces the one mailed before. The expiry stays where the sign-in put it.
     *
     * @return bool|null Null when nothing waits any more, false while {@see self::retryAfter()} has not passed.
     *
     * @throws AuthenticationException When the account was claimed or reset while this ran.
     */
    public function resend(SocialLinkConfirmation $found): ?bool
    {
        $account = MagicStarter::userModel()::query()->find($found->user_id);

        if (! $account instanceof Model || ! $account instanceof Authenticatable) {
            return null;
        }

        [$confirmation, $token] = SignInStamp::guard(
            $account,
            function (Model&Authenticatable $locked) use ($found): array {
                $confirmation = self::live()
                    ->whereNull('confirmed_at')
                    ->whereKey($found->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($confirmation === null || ! self::stands($confirmation, $locked)) {
                    return [null, null];
                }

                return [$confirmation, $this->mayMail($confirmation) ? $this->newLink($confirmation) : null];
            },
        );

        if ($confirmation === null) {
            return null;
        }

        if ($token === null) {
            return false;
        }

        $this->mail($confirmation, $token, $account);

        return true;
    }

    /**
     * The seconds until the address can be mailed for this confirmation again.
     */
    public function retryAfter(SocialLinkConfirmation $confirmation): int
    {
        $seconds = 0;
        $limits = $this->limits($confirmation);

        // With no live link there is no mail to wait behind: only the day's limit holds.
        if ($confirmation->link_hash === null) {
            unset($limits[$this->waitKey($confirmation)]);
        }

        foreach ($limits as $key => [$attempts]) {
            if (RateLimiter::tooManyAttempts($key, $attempts)) {
                $seconds = max($seconds, RateLimiter::availableIn($key));
            }
        }

        return $seconds;
    }

    /**
     * Keep Apple's refresh token for the link to take, so an account deletion can revoke the grant.
     *
     * Redeeming it takes a network call and the mail is already out, so the link may have been confirmed meanwhile:
     * then the token goes to the link itself. Best effort there, as the redemption is: a failure is reported and the
     * sign-in still gets its answer.
     */
    public function keepGrant(
        SocialLinkConfirmation $confirmation,
        #[SensitiveParameter] ?string $refreshToken,
        ?string $clientId,
    ): void {
        if ($refreshToken === null) {
            return;
        }

        $confirmed = DB::transaction(function () use ($confirmation, $refreshToken, $clientId): bool {
            $locked = SocialLinkConfirmation::query()->whereKey($confirmation->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->confirmed_at !== null) {
                return $locked !== null;
            }

            $locked->forceFill([
                'refresh_token' => $refreshToken,
                'client_id' => $clientId,
            ])->save();

            return false;
        });
        $account = $confirmed ? MagicStarter::userModel()::query()->find($confirmation->user_id) : null;

        if (! $account instanceof Authenticatable) {
            return;
        }

        $identity = new VerifiedIdentity(
            provider: $confirmation->provider,
            providerUserId: $confirmation->provider_user_id,
            email: $confirmation->email,
            emailVerified: true,
            tenantId: $confirmation->tenant_id,
        );

        rescue(
            static fn () => app(ConnectsSocialAccounts::class)->connect($account, $identity, $refreshToken, $clientId),
            report: true,
        );
    }

    /**
     * End every confirmation of an account, once its password or address changed.
     */
    public function drop(Model $account): void
    {
        // The feature can be on before the migration has run, and a password change must not fail for that.
        if (! Schema::hasTable((new SocialLinkConfirmation)->getTable())) {
            return;
        }

        SocialLinkConfirmation::query()->where('user_id', $account->getKey())->delete();
    }

    /**
     * Confirmations that have not expired.
     *
     * @return Builder<SocialLinkConfirmation>
     */
    public static function live(): Builder
    {
        return SocialLinkConfirmation::query()->where('expires_at', '>', Carbon::now());
    }

    /**
     * Whether the account still has the password and the address it had when the confirmation was asked for.
     *
     * The model listener drops the rows on a change; this also holds for a write that fires no model event.
     */
    public static function stands(SocialLinkConfirmation $confirmation, Model&Authenticatable $account): bool
    {
        return hash_equals($confirmation->stamp, self::stampOf($account))
            && Str::lower((string) $account->getAttribute('email')) === $confirmation->email;
    }

    /**
     * Whether the link's token is the one last mailed for this confirmation.
     */
    public static function isLinkOf(SocialLinkConfirmation $confirmation, #[SensitiveParameter] string $token): bool
    {
        return $confirmation->link_hash !== null
            && hash_equals($confirmation->link_hash, self::linkHash($confirmation, $token));
    }

    public static function expiresMinutes(): int
    {
        // Read with a default: a config published before this block has no such key.
        return max(1, (int) config(
            'magic-starter.social_link_confirmation.expires_minutes',
            self::DEFAULT_EXPIRES_MINUTES,
        ));
    }

    private static function newExpiry(): Carbon
    {
        return Carbon::now()->startOfSecond()->addMinutes(self::expiresMinutes());
    }

    private static function stampOf(Model&Authenticatable $account): string
    {
        return self::hash('stamp', SignInStamp::of($account) . '|' . $account->getAuthPassword());
    }

    private static function linkHash(SocialLinkConfirmation $confirmation, #[SensitiveParameter] string $token): string
    {
        return self::hash('link', $confirmation->getKey() . '|' . $confirmation->email . '|' . $token);
    }

    private static function hash(string $purpose, #[SensitiveParameter] string $value): string
    {
        return KeyedHash::of("social-link-{$purpose}|{$value}");
    }

    /**
     * The wait between two mails of one identity, and the mails one address is sent a day.
     *
     * @return array<string, array{int, int}> Limiter key to its attempts and its seconds.
     */
    private function limits(SocialLinkConfirmation $confirmation): array
    {
        $limits = [
            'magic-starter:social-link-mail-day:' . KeyedHash::of($confirmation->email) => [
                (int) config('magic-starter.social_link_confirmation.mails_per_address_per_day', 10),
                86400,
            ],
        ];
        $wait = (int) config(
            'magic-starter.social_link_confirmation.resend_wait_seconds',
            self::DEFAULT_RESEND_WAIT_SECONDS,
        );

        if ($wait > 0) {
            $limits[$this->waitKey($confirmation)] = [1, $wait];
        }

        return $limits;
    }

    private function waitKey(SocialLinkConfirmation $confirmation): string
    {
        return 'magic-starter:social-link-mail:' . KeyedHash::of(
            "{$confirmation->user_id}|{$confirmation->provider}|{$confirmation->provider_user_id}",
        );
    }

    /**
     * Count a mail when no limit stands in its way.
     */
    private function mayMail(SocialLinkConfirmation $confirmation): bool
    {
        if ($this->retryAfter($confirmation) > 0) {
            return false;
        }

        foreach ($this->limits($confirmation) as $key => [, $seconds]) {
            RateLimiter::hit($key, $seconds);
        }

        return true;
    }

    /**
     * Set a new link on the row and answer its token.
     */
    private function newLink(SocialLinkConfirmation $confirmation): string
    {
        $token = Str::random(40);
        $confirmation->forceFill([
            'link_hash' => self::linkHash($confirmation, $token),
        ])->save();

        return $token;
    }

    private function mail(
        SocialLinkConfirmation $confirmation,
        #[SensitiveParameter] string $token,
        Model&Authenticatable $account,
    ): void {
        $notification = new SocialLinkConfirmationNotification(
            link: VerificationUrl::socialLink($confirmation->getKey(), $token, $confirmation->expires_at),
            provider: $confirmation->provider,
            minutes: (int) ceil(Carbon::now()->diffInMinutes($confirmation->expires_at)),
        );

        Notification::route('mail', $confirmation->email)
            ->notify($notification->locale(MailLocale::for($account)));
    }
}
