<?php

namespace AnilcanCakir\MagicStarter\Http\Resources;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\IdentityCodeRecipient;
use AnilcanCakir\MagicStarter\Support\PendingEmail;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use AnilcanCakir\MagicStarter\Support\UserPassword;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class UserResource extends JsonResource
{
    /**
     * Transform the user into an array.
     *
     * Consumer fields registered through `MagicStarter::serializeUserUsing`
     * are merged over the package's own. A consumer that adds a column to
     * `users` has no other way to publish it: this resource is not resolved
     * through the container, so it cannot be swapped, and every endpoint that
     * serialises a user comes through here.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [...$this->packageFields(), ...MagicStarter::extraUserFields($this->resource, $request)];
    }

    /**
     * The fields this package publishes itself.
     *
     * Takes no request, unlike `toArray`: every value here comes from the
     * resource or from a feature flag.
     *
     * @return array<string, mixed>
     */
    private function packageFields(): array
    {
        // The social fields ride on `HasSocialAccounts`: a user model without
        // it keeps serialising, minus them.
        $hasSocialAccounts = method_exists($this->resource, 'socialAccounts');
        $suspension = Suspension::of($this->resource);
        $pendingEmail = PendingEmail::of($this->resource);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'is_guest' => (bool) $this->is_guest,
            'email_verified_at' => $this->email_verified_at,
            // The address waiting to be proven; `email` signs in until then.
            'pending_email' => $this->when(
                Features::hasPendingEmailFeatures(),
                fn () => $pendingEmail?->address,
            ),
            'pending_email_expires_at' => $this->when(
                Features::hasPendingEmailFeatures(),
                fn () => $pendingEmail?->expiresAt,
            ),
            // Always sent, so a client can tell "no" from an older server; a model
            // without the package's `MustVerifyEmail` verifies nothing.
            'requires_email_verification' => method_exists($this->resource, 'requiresEmailVerification') &&
                $this->resource->requiresEmailVerification(),
            'locale' => $this->locale,
            'timezone' => $this->timezone,
            'profile_photo_url' => $this->profile_photo_url,
            'two_factor_enabled' => method_exists($this->resource, 'hasEnabledTwoFactorAuthentication') &&
                $this->resource->hasEnabledTwoFactorAuthentication(),
            'has_password' => $this->when(
                $this->resource instanceof Authenticatable,
                fn () => UserPassword::isSet($this->resource),
            ),
            // Where `POST auth/otp/send` mails or texts the code that
            // `POST user/confirm-identity` takes; null when none would do.
            'identity_code_channel' => $this->when(
                $this->resource instanceof Authenticatable,
                fn () => IdentityCodeRecipient::for($this->resource)?->channel,
            ),
            'social_accounts' => $this->when(
                Features::hasSocialLoginFeatures() && $hasSocialAccounts,
                fn () => $this->socialAccounts->map(fn ($account): array => [
                    'provider' => $account->provider,
                    'email_at_link' => $account->email_at_link,
                    'created_at' => $account->created_at,
                    'revoked_at' => $account->revoked_at,
                ])->all(),
            ),
            'deletion_scheduled_at' => $this->when(
                $hasSocialAccounts,
                fn () => $this->deletion_scheduled_at,
            ),
            // The day the scheduled deletion takes the account, as `Y-m-d`; null while none is scheduled.
            'purge_on' => $this->when(
                $hasSocialAccounts,
                fn () => static::purgeOn($this->deletion_scheduled_at),
            ),
            'suspension' => $this->when($suspension !== null, fn () => $suspension?->toArray()),
            'current_team' => $this->when(
                Features::hasTeamFeatures()
                    && method_exists($this->resource, 'getCurrentTeamOrPersonal')
                    && $this->getCurrentTeamOrPersonal() !== null,
                fn () => new TeamResource($this->getCurrentTeamOrPersonal()),
            ),
            'all_teams' => $this->when(
                Features::hasTeamFeatures()
                    && method_exists($this->resource, 'allTeams'),
                fn () => TeamResource::collection($this->allTeams()),
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * The day, as `Y-m-d` in the application's timezone, on which an account scheduled for deletion is gone.
     *
     * @param  mixed  $scheduledAt  `deletion_scheduled_at` as the user model holds it
     * @param  int|null  $graceDays  null for `account_deletion.grace_days`
     * @return string|null null when no deletion is scheduled
     */
    public static function purgeOn(mixed $scheduledAt, ?int $graceDays = null): ?string
    {
        if (blank($scheduledAt)) {
            return null;
        }

        $graceDays ??= (int) config('magic-starter.account_deletion.grace_days', 30);

        return Carbon::parse($scheduledAt)->addDays(max(0, $graceDays))->toDateString();
    }
}
