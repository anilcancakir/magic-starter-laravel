# Service Provider

What `MagicStarterServiceProvider` registers and in which order: config, contract bindings, routes, rate limiters, Sanctum and password reset customisation, event listeners, the team policy, translations and the publish tags.

- [Quick Reference](#quick-reference)
- [Introduction](#introduction)
- [Bootstrap Lifecycle](#bootstrap-lifecycle)
- [Contract Bindings](#contract-bindings)
- [Route Registration](#route-registration)
- [Rate Limiters](#rate-limiters)
- [Sanctum Customization](#sanctum-customization)
- [Password Reset URL](#password-reset-url)
- [Event Listeners](#event-listeners)
- [Team Policy](#team-policy)
- [Translation Loading](#translation-loading)
- [Configuration Publishing](#configuration-publishing)
- [Install Command](#install-command)
- [Related Documentation](#related-documentation)

<a name="quick-reference"></a>
## Quick Reference

| To do this | Do this |
|:-----------|:--------|
| Replace a default action | `$this->app->bind(Contract::class, YourAction::class)` in your `AppServiceProvider::register()`. |
| Skip the package routes | Call `MagicStarter::ignoreRoutes()` in `register()` and define your own. |
| Move the routes | Set `magic-starter.route_prefix`. The social callback routes under `magic-starter/social/` load outside the prefix and stay where they are. |
| Add middleware to the routes | List it in `magic-starter.route_middleware`. |
| Publish an asset | `php artisan vendor:publish --tag=<tag>`; the tags are listed under [Configuration Publishing](#configuration-publishing). |

<a name="introduction"></a>
## Introduction

`AnilcanCakir\MagicStarter\MagicStarterServiceProvider` is the single entry point for the package. It is registered automatically through Laravel's package auto-discovery mechanism (`extra.laravel.providers` in `composer.json`), so no manual registration is required in `config/app.php`.

The provider is responsible for merging configuration, binding every action contract to its default implementation, suppressing Sanctum's own migrations, registering rate limiters, loading routes, wiring event listeners, and publishing all publishable assets.

> [!NOTE]
> All bindings use `bind()` (transient), not `singleton()`, so a fresh action instance is resolved per request. The exceptions are `TwoFactorAuthenticationProvider`, which wraps a stateless TOTP library that is safe to share, and `Social\AppleProviderFactory`, which hands every Apple provider one HTTP client.

<a name="bootstrap-lifecycle"></a>
## Bootstrap Lifecycle

`MagicStarterServiceProvider` follows the standard two-phase Laravel provider lifecycle.

### `register()`

Runs before the application fully boots. Only IoC container work happens here:

1. Merges `config/magic-starter.php` under the `magic-starter` key via `mergeConfigFrom()`.
2. Calls `Sanctum::ignoreMigrations()` to prevent Sanctum from auto-loading its own `personal_access_tokens` migration (the package ships a custom version with additional device info columns).
3. Binds all action contracts to their default implementations (see [Contract Bindings](#contract-bindings)).

### `boot()`

Runs after all providers have registered. All side-effectful setup happens here, in this order:

1. `configureRateLimiting()`: registers named `RateLimiter` definitions.
2. Sanctum model swap: `Sanctum::usePersonalAccessTokenModel(Models\PersonalAccessToken::class)`.
3. Password reset URL customization via `ResetPassword::createUrlUsing()`.
4. Team policy and `Registered` event listener registration (when `Features::hasTeamFeatures()`).
5. Notification channel gating listener registration (when `Features::hasNotificationFeatures()`).
6. Middleware priority: `EnforceSuspension` and `RequireVerifiedEmail` run after the authentication. Then translation loading via `loadTranslationsFrom()`.
7. Route loading via `loadRoutesFrom()` (unless `MagicStarter::shouldIgnoreRoutes()`). With `social-login` on, `routes/social.php` loads as well: the provider callback and Apple notification routes, outside the route prefix.
8. With `social-login` on: wires the Microsoft Socialite driver, and logs a warning when `social.redirects.android` is set and is not an https App Link.
9. Console-only: command registration and `publishes()` / `publishesMigrations()` calls.

<a name="contract-bindings"></a>
## Contract Bindings

All bindings are registered in `register()`. Each entry maps an interface from `Contracts/` to a default action in `Actions/`. Consuming applications override any binding with `$this->app->bind(...)` in their own `AppServiceProvider::register()`.

| Contract | Default Implementation | Domain |
|:---------|:-----------------------|:-------|
| `Contracts\CreatesUsers` | `Actions\CreateUser` | Auth |
| `Contracts\UpdatesUserProfiles` | `Actions\UpdateUserProfile` | Auth / Profile |
| `Contracts\UpdatesUserPasswords` | `Actions\UpdateUserPassword` | Auth |
| `Contracts\ConfirmsPendingEmails` | `Actions\ConfirmPendingEmail` | Auth / Profile |
| `Contracts\CompletesPendingSignUps` | `Actions\CompletePendingSignUp` | Auth |
| `Contracts\ConfirmsSocialLinks` | `Actions\ConfirmSocialLink` | Social login |
| `Contracts\DeletesUsers` | `Actions\DeleteUser` | Auth |
| `Contracts\SchedulesUserDeletion` | `Actions\ScheduleUserDeletion` | Account deletion |
| `Contracts\ReleasesUserBilling` | `Actions\ReleaseUserBilling` | Account deletion |
| `Contracts\CreatesTeams` | `Actions\CreateTeam` | Teams |
| `Contracts\UpdatesTeams` | `Actions\UpdateTeam` | Teams |
| `Contracts\DeletesTeams` | `Actions\SubscriptionGuardedDeleteTeam` | Teams |
| `Contracts\TrashesTeams` | `Actions\SubscriptionGuardedTrashTeam` | Teams |
| `Contracts\AddsTeamMembers` | `Actions\AddTeamMember` | Teams |
| `Contracts\RemovesTeamMembers` | `Actions\RemoveTeamMember` | Teams |
| `Contracts\InvitesTeamMembers` | `Actions\InviteTeamMember` | Teams |
| `Contracts\AcceptsTeamInvitations` | `Actions\AcceptTeamInvitation` | Teams |
| `Contracts\UpdatesTeamMemberRoles` | `Actions\UpdateTeamMemberRole` | Teams |
| `Contracts\CreatesGuestUsers` | `Actions\CreateGuestUser` | Guest Auth |
| `Contracts\SendsOtpCodes` | `Actions\LogOtpProvider` | OTP |
| `Contracts\SendsEmailOtpCodes` | `Actions\SendEmailOtpCode` | OTP |
| `Contracts\VerifiesOtpCodes` | `Actions\CacheOtpVerifier` | OTP |
| `Contracts\ResolvesOtpUsers` | `Actions\ResolveOtpUser` | OTP |
| `Contracts\EnablesTwoFactorAuthentication` | `Actions\EnableTwoFactorAuthentication` | 2FA |
| `Contracts\ConfirmsTwoFactorAuthentication` | `Actions\ConfirmTwoFactorAuthentication` | 2FA |
| `Contracts\DisablesTwoFactorAuthentication` | `Actions\DisableTwoFactorAuthentication` | 2FA |
| `Contracts\GeneratesNewRecoveryCodes` | `Actions\GenerateNewRecoveryCodes` | 2FA |
| `Contracts\ResolvesSocialUsers` | `Actions\ResolveSocialUser` | Social login |
| `Contracts\CreatesUsersFromProvider` | `Actions\CreateUserFromProvider` | Social login |
| `Contracts\ConnectsSocialAccounts` | `Actions\ConnectSocialAccount` | Social login |
| `Contracts\DisconnectsSocialAccounts` | `Actions\DisconnectSocialAccount` | Social login |
| `Contracts\SetsUserPasswords` | `Actions\SetUserPassword` | Social login |
| `Contracts\CreatesAnnouncements` | `Actions\CreateAnnouncement` | Announcements |
| `Contracts\UpdatesAnnouncements` | `Actions\UpdateAnnouncement` | Announcements |
| `Contracts\DeletesAnnouncements` | `Actions\DeleteAnnouncement` | Announcements |
| `Contracts\UpdatesRemoteSwitches` | `Actions\UpdateRemoteSwitch` | Remote switches |
| `Contracts\SuspendsUsers` | `Actions\SuspendUser` | Suspensions |
| `Contracts\LiftsSuspensions` | `Actions\LiftSuspension` | Suspensions |

In addition to the interface bindings, `Support\TwoFactorAuthenticationProvider` and `Social\AppleProviderFactory` are registered as **singletons**:

```php
$this->app->singleton(Support\TwoFactorAuthenticationProvider::class);
$this->app->singleton(Social\AppleProviderFactory::class);
```

> [!NOTE]
> To replace a default implementation, bind the contract in your `AppServiceProvider::register()` **after** the package provider has run. Because `MagicStarterServiceProvider` uses `bind()`, your later binding wins for all subsequent resolutions in the same request.

**Example override:**

```php
// app/Providers/AppServiceProvider.php
use AnilcanCakir\MagicStarter\Contracts\CreatesUsers;

public function register(): void
{
    $this->app->bind(CreatesUsers::class, \App\Actions\MagicStarter\CreateUser::class);
}
```

<a name="route-registration"></a>
## Route Registration

Routes are loaded in `boot()` from `src/routes/api.php`:

```php
if (! MagicStarter::shouldIgnoreRoutes()) {
    $this->loadRoutesFrom(__DIR__ . '/routes/api.php');
}
```

Call `MagicStarter::ignoreRoutes()` in your `AppServiceProvider::register()` to skip route loading entirely and define your own routes manually.

The route prefix is read from `config('magic-starter.route_prefix')` (default: `api/v1`) and applied globally to all package routes. Every route group is additionally gated by its corresponding feature flag: routes for disabled features are never registered.

<a name="rate-limiters"></a>
## Rate Limiters

`configureRateLimiting()` registers named `RateLimiter` definitions. The ones below are keyed by a combination of IP address and a request-specific discriminator to prevent credential-stuffing while not unfairly blocking shared NATs. An IPv6 address is collapsed to its /64 before it becomes part of a key (an IPv4 address is used as is), because one subscriber is routinely handed a whole /64 and a key on the full address would give that host a fresh bucket per address.

| Limiter Name | Limit | Key Strategy |
|:-------------|:------|:-------------|
| `magic-starter-auth-login` | 5 / minute | `ip\|email`, or `ip` where the phone alone signs in |
| `magic-starter-auth-login` | 60 / minute | `ip` |
| `magic-starter-auth-register` | 3 / minute | `ip` |
| `magic-starter-auth-social` | 10 / minute | `ip\|provider` |
| `magic-starter-auth-password-reset` | 3 / minute | `ip\|email` |
| `magic-starter-auth-password-reset` | 30 / minute | `ip` |
| `magic-starter-2fa-challenge` | 5 / minute and 20 / hour | the account in the challenge |
| `magic-starter-2fa-challenge` | 30 / minute | `ip` |
| `magic-starter-guest-auth` | 10 / minute | `ip\|device_id` |
| `magic-starter-guest-auth` | 60 / minute | `ip` |
| `magic-starter-otp` (send) | `otp.max_sends_per_ip` / `otp.send_window_minutes` | `ip` |
| `magic-starter-otp` (send) | half of `otp.max_sends`, rounded up / `otp.send_window_minutes` | `ip\|send\|recipient` |
| `magic-starter-otp` (send) | 1 / `otp.resend_seconds` and `otp.max_sends` / `otp.send_window_minutes` | `recipient` |
| `magic-starter-otp` (send), through `Support\OtpDayLimit`, counted by the send before the code goes out | `otp.max_sends_per_day` / day | `magic-starter-otp-day\|recipient` |
| the same; the only day limit for an IP a right code came from in the last 30 days | half of `otp.max_sends_per_day`, rounded up / day | `magic-starter-otp-day\|recipient\|ip` |
| the same, past the day limit, for an IP that sent the recipient none that day | 1 / hour | `magic-starter-otp-spare\|recipient` |
| `magic-starter-otp` (send), a signed-in account to the verified email it confirms its identity with | the same numbers per recipient and share | `user.id` for the recipient, `token.id` for the IP in a share |
| `magic-starter-otp` (verify) | 30 / minute | `ip` |
| `magic-starter-otp` (verify) | `otp.max_guesses` / 5 minutes | `ip\|verify\|recipient\|send id` |
| `magic-starter-confirm-identity` | `otp.max_guesses` / 5 minutes | `user.id` |
| `magic-starter-identity-check` | 10 / minute and 30 / hour | `user.id\|token.id` |
| `magic-starter-identity-check` | 100 / hour | `user.id` |
| `magic-starter-contact-change` | `profile.contact_changes_per_hour` / hour, only for a changed email or phone | `user.id` |
| the same, with `pending-email` on | half of `profile.contact_changes_per_hour`, rounded up / hour | `user.id\|token.id` |
| the same, with `pending-email` on | `profile.contact_changes_per_hour_per_ip` / hour | `ip` |
| the same, with `pending-email` on | `profile.email_changes_per_address_per_day` / day | the new email |
| `magic-starter-pending-email` | 10 / minute and 30 / hour | `user.id\|token.id` |
| `magic-starter-pending-email` | 60 / hour | `user.id` |
| `magic-starter-pending-sign-up` | `pending_sign_up.requests_per_hour_per_ip` / hour, with `pending-sign-up` on | `ip` |
| `magic-starter-pending-sign-up` | `pending_sign_up.mails_per_address_per_day` / day | the receiving email |
| `magic-starter-pending-sign-up-session` | 30 / minute | `ip` |
| `magic-starter-social-link` | `social_link_confirmation.requests_per_hour_per_ip` / hour | `ip` |
| `magic-starter-social-link-session` | 30 / minute | `ip` |
| `magic-starter-social-link-open` | 30 / minute | `ip` |
| `magic-starter-settings` | 30 / minute | `ip` |
| `magic-starter-email-verification` | 1 / minute | `user.id` or `ip` |
| `magic-starter-auth-handoff` | 10 / minute | `user.id\|ip` |
| `magic-starter-auth-handoff-exchange` | 10 / minute | `ip` |
| `magic-starter-device-issue` | 10 / minute | `ip` (IPv6 by /64) |
| `magic-starter-device-token` | 60 / minute | `ip` (IPv6 by /64) |
| `magic-starter-device-approve` | 10 / 10 minutes, twice | `user.id` and, separately, `ip` (IPv6 by /64) |
| `magic-starter-releases` | 60 / minute | `ip` |
| `magic-starter-announcements` | 60 / minute | `ip` (IPv6 by /64) |
| `magic-starter-push-test` | 5 / minute | `user.id` or `ip` |
| `magic-starter-photo` | 10 / minute, only for a request that carries a `photo` file | `user.id` |

The request field in a key counts as empty unless it is a string: a limiter runs before validation. `email` is cut to 255 characters, lowercased and stripped of accents and marks first, so the usual spellings of one address share a bucket; the limit per IP holds for the rest. An email, a phone number and a device id enter a key as a hash keyed with `APP_KEY`, never as typed.

The two-factor challenge counts every request with a live challenge for an account, right codes included. A person who has used the 20 of an hour waits for it to end; their other devices stay signed in. The challenge a [sign-in handoff](../basics/sign-in-handoff.md) returns counts apart from a sign-in's, with the same numbers. `Retry-After` names the limit that refused, so it can say a minute first and the rest of the hour on the next try.

`magic-starter-identity-check` covers every signed-in route that asks for the password or a code: the password change, setting a password, the account deletion, a change of email address with `pending-email` on, ending sessions, the two-factor and recovery-code routes, the link ticket and a native social connect. They share one budget per session and a wider one per account, and right proofs count too. The sessions a handoff or a device code opened (their token carries `MagicStarter::OPENED_SESSION_ABILITY`) count as one session. A token without the `required_ability` spends only its session budget on a route that refuses it. The approval of a device code has its own limit.

The support routes carry their own limiters, described with the [support desk](../basics/support.md).

The `magic-starter-otp` limiter is a single named limiter that branches internally on whether the request path contains `otp/send`. The recipient is the phone, or the email in lower case. The guess limit adds a random id that every send caches for the life of its code (`CacheOtpVerifier::sendKey()`), so a newly sent code starts from zero; with no id cached the recipient alone is counted.

The `X-RateLimit-Remaining` of `otp/verify` therefore shows anyone who polls it that a code was sent to a recipient in the last five minutes, which the wait on `otp/send` shows as well. It does not show whether the code was used, because the id stays when a right code is spent, nor whether an account exists, because an id is cached for every recipient asked for, known or not.

The `magic-starter-auth-social` limiter covers every social route: the redirect, the exchange, the native token endpoint, the provider callback, and the authenticated link ticket, disconnect and set-password routes. The `provider` half of the key is the `{provider}` route segment, so it is empty on the routes that carry none, and those share one bucket per IP. See [Social Login](../basics/social-login.md).

<a name="sanctum-customization"></a>
## Sanctum Customization

The package performs two distinct Sanctum customizations.

### Migration Suppression (`register()`)

```php
if (class_exists(Sanctum::class) && method_exists(Sanctum::class, 'ignoreMigrations')) {
    Sanctum::ignoreMigrations();
}
```

This prevents Sanctum from publishing or running its own `personal_access_tokens` migration, because the package ships its own version plus an additive migration (`add_device_info_to_personal_access_tokens_table`) that adds:

- `ip_address`: `string(45)`, nullable, stores the client's IPv4 or IPv6 address.
- `user_agent`: `text`, nullable, stores the raw `User-Agent` header.

### Model Swap (`boot()`)

```php
Sanctum::usePersonalAccessTokenModel(Models\PersonalAccessToken::class);
```

`Models\PersonalAccessToken` extends `Laravel\Sanctum\PersonalAccessToken` and applies `ConditionallyUsesUuids` so that token IDs respect the application's UUID/integer PK configuration.

> [!NOTE]
> Both Sanctum customizations are wrapped in `class_exists(Sanctum::class)` guards. If the application does not have `laravel/sanctum` installed, both calls are silently skipped.

<a name="password-reset-url"></a>
## Password Reset URL

The package customizes the password reset notification URL in `boot()` so that it points at the frontend application rather than the backend:

```php
ResetPassword::createUrlUsing(function (object $notifiable, string $token) {
    $frontendUrl = FrontendUrl::baseOrNull() ?? rtrim(url('/'), '/');

    return "{$frontendUrl}/auth/reset-password?" . http_build_query([
        'token' => $token,
        'email' => (string) $notifiable->getEmailForPasswordReset(),
    ], '', '&', PHP_QUERY_RFC3986);
});
```

The URL is constructed as:

```
{frontend_url}/auth/reset-password?token={token}&email={email}
```

Both values are percent-encoded, so an address such as `ada+work@example.com` arrives as `ada%2Bwork%40example.com`. Any query parser on the client decodes it.

Config resolution falls back from `magic-starter.frontend_url` → `app.frontend_url`, so either key works, and the URL is absolute in every configuration: with neither key usable it falls back to the application root rather than emitting a host-less `/auth/reset-password?token=...` that no mail client can resolve.

`Support\FrontendUrl::baseOrNull()` is the shared predicate behind all three link builders (this one, `TeamInvitationNotification`, `VerifyEmailNotification`). It answers `null` for four inputs, not one: a missing key, an empty string, a whitespace-only value, and a slash-only value.

> [!WARNING]
> This is why the fallback cannot be written as `config('magic-starter.frontend_url', config('app.frontend_url'))`, which is what this section used to show. `config()`'s default argument fires for an ABSENT key, and `MAGIC_STARTER_FRONTEND_URL=` makes the key present-and-EMPTY, so `app.frontend_url` was dead configuration and an operator who set it got nothing.

> [!NOTE]
> This customization is unconditional: it runs regardless of which features are enabled. If your application uses a different reset URL structure, override it after the package provider boots by calling `ResetPassword::createUrlUsing()` again in your own `AppServiceProvider::boot()`.

<a name="event-listeners"></a>
## Event Listeners

The provider registers two event listeners, each guarded by a feature flag check.

### Personal Team Creation

**Condition:** `Features::hasTeamFeatures()` returns `true`.

```php
Event::listen(Registered::class, Listeners\CreatePersonalTeamListener::class);
```

`CreatePersonalTeamListener` handles `Illuminate\Auth\Events\Registered`. When a new user registers, the listener:

1. Performs an idempotency check via a direct DB query (not a cached relationship) to prevent duplicate teams from race conditions or repeated event dispatches.
2. Creates a personal team named using the user's first name and locale (via `magic-starter::teams.personal_team_name` translation key).
3. Attaches the user to the new team's membership pivot with `Role::OWNER`.
4. Clears the `ownedTeams` and `teams` cached relations on the user.
5. Sets `current_team_id` on the user to the new team's ID.

### Notification Channel Gating

**Condition:** `Features::hasNotificationFeatures()` returns `true`.

```php
Event::listen(NotificationSending::class, Listeners\GateNotificationChannels::class);
```

`GateNotificationChannels` handles `Illuminate\Notifications\Events\NotificationSending` (fired per-channel, per-notifiable before delivery). The listener:

1. Resolves the notification class FQCN from the event.
2. Returns `true` (allow) if the notification class is not registered in `NotificationPreferenceRegistry`.
3. Returns `true` if the notifiable does not implement `prefers()`.
4. Returns `true` for unknown or locked channels.
4a. Returns `true` when the notification implements `BypassesNotificationPreferences` and `bypassesPreference($notifiable, $logicalChannel)` says so.
5. Calls `$notifiable->prefers($slug, $logicalChannel)` as the final gate; returning `false` cancels delivery for that channel.

<a name="team-policy"></a>
## Team Policy

When `Features::hasTeamFeatures()` is `true`, the provider auto-registers `Policies\TeamPolicy` for the resolved team model:

```php
Gate::policy(MagicStarter::teamModel(), Policies\TeamPolicy::class);
```

`MagicStarter::teamModel()` resolves dynamically: it checks `config('magic-starter.models.team')` first, then falls back to `App\Models\Team` via `class_exists()`. This ensures the policy is registered against whatever model class the consuming application is using.

> [!NOTE]
> If you publish team model stubs and rename the model class, ensure `config('magic-starter.models.team')` reflects the new FQCN, or the policy will be registered against the wrong class.

<a name="translation-loading"></a>
## Translation Loading

```php
$this->loadTranslationsFrom(__DIR__ . '/../lang', 'magic-starter');
```

Translation files are loaded under the `magic-starter` namespace. All package-owned translatable strings (e.g., team name templates, validation messages) use this namespace prefix, for example `magic-starter::teams.personal_team_name`.

To override translations, publish them with:

```bash
php artisan vendor:publish --tag=magic-starter-lang
```

Published files land in `lang/vendor/magic-starter/`.

<a name="configuration-publishing"></a>
## Configuration Publishing

All publish registrations are wrapped in `if ($this->app->runningInConsole())` to avoid overhead during normal request handling. The following tags are registered:

| Tag | Source | Destination |
|:----|:-------|:------------|
| `magic-starter-config` | `config/magic-starter.php` | `config/magic-starter.php` |
| `magic-starter-migrations` | `database/migrations/` | `database/migrations/` |
| `magic-starter-stubs` | `stubs/actions/` | `app/Actions/MagicStarter/` |
| `magic-starter-policies` | `stubs/policies/` | `app/Policies/` |
| `magic-starter-models` | `stubs/models/Team.php`, `TeamUser.php`, `TeamInvitation.php` | `app/Models/` |
| `magic-starter-lang` | `lang/` | `lang/vendor/magic-starter/` |
| `magic-starter-user-model` | `stubs/models/User.php` | `app/Models/User.php` |
| `magic-starter-factories` | `stubs/factories/UserFactory.php` | `database/factories/UserFactory.php` |

Migrations are registered via `publishesMigrations()` (introduced in Laravel 11) rather than `publishes()`, which enables the `--ansi` timestamping behaviour and migration status tracking.

> [!NOTE]
> The `magic-starter-policies` tag publishes a `TeamPolicy` stub to `app/Policies/`. If your application already has a `TeamPolicy`, use `--force` to overwrite it or merge manually.

<a name="install-command"></a>
## Install Command

```php
$this->commands([InstallCommand::class]);
```

`Console\InstallCommand` is registered only when running in the console. The command (`magic-starter:install`) provides an interactive setup wizard (Laravel Prompts) and a non-interactive flag-driven mode for CI pipelines. It publishes config, selectively publishes feature-relevant migrations, optionally publishes team model stubs, and can immediately run `php artisan migrate`.

See the [Installation guide](../getting-started/installation.md) for full usage documentation including all available `--flags`.

<a name="related-documentation"></a>
## Related Documentation

- [Action Contracts](./action-contracts.md): what each bound contract does and how to override it.
- [Installation](../getting-started/installation.md): the install command and the publish tags in use.
- [Configuration](../getting-started/configuration.md): `route_prefix`, `route_middleware` and the feature flags that gate the routes.
- [Models](./models.md): how the model classes the provider hands to Sanctum and the policy are resolved.
