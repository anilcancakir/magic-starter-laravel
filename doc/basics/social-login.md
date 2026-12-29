# Social Login

Sign in with Google, Apple, GitHub and Microsoft through a backend-hosted browser flow or a native ID token, and connect or disconnect a provider from a signed-in profile.

- [Quick Reference](#quick-reference)
- [Introduction](#introduction)
- [Requirements](#requirements)
- [Provider Setup](#provider-setup)
- [Configuration](#configuration)
- [Browser Flow](#browser-flow)
- [Native Token Endpoint](#native-token-endpoint)
- [Accounts and Identity](#accounts-and-identity)
  - [Provisional links](#provisional-links)
  - [Claiming an unverified account](#claiming-an-unverified-account)
  - [Data the first registrant saved](#claimed-account-data)
- [Link Confirmation by Mail](#link-confirmation)
- [Sign-Up Fields](#sign-up-fields)
- [Connect a Provider](#connect-a-provider)
- [Disconnect a Provider](#disconnect-a-provider)
- [Set a Password](#set-a-password)
- [Step-Up Confirmation](#step-up-confirmation)
- [Apple Notifications](#apple-notifications)
- [Error Codes](#error-codes)
- [Gotchas](#gotchas)
- [Related Documentation](#related-documentation)

<a name="quick-reference"></a>
## Quick Reference

Enable `Features::socialLogin()`; while it is off, no route below exists but `POST {prefix}/user/password/set`. `{prefix}` is the `route_prefix` config value.

| Endpoint | Auth | Does |
|:---------|:-----|:-----|
| `GET {prefix}/auth/social/{provider}/redirect` | none | Starts the browser flow. |
| `GET\|POST /magic-starter/social/{provider}/callback` | none | The fixed callback you register in each provider console. It has no route prefix. |
| `POST {prefix}/auth/social/exchange` | none | Trades the one-time code for a session. |
| `POST {prefix}/auth/social/{provider}/token` | none, or a bearer for `connect` | Signs in, connects or confirms with a native ID token. |
| `POST {prefix}/user/social-accounts/link-ticket` | `auth:sanctum` | Mints the single-use ticket that connects a provider. |
| `DELETE {prefix}/user/social-accounts/{provider}` | `auth:sanctum` | Disconnects a provider. |
| `POST {prefix}/user/password/set` | `auth:sanctum` | Sets a first password on a password-less account. |
| `POST /magic-starter/social/apple/notifications` | Apple's signed payload | Receives Apple's server-to-server notifications. |

With [`social-link-confirmation`](#link-confirmation) on, a held address can be connected by a mailed link.

A refusal carries a machine `code` such as `social_email_taken`; see [Error Codes](#error-codes).

<a name="introduction"></a>
## Introduction

Social login signs users in with Google, Apple, GitHub and Microsoft. There are two ways in. The **browser flow** is hosted by the backend: the app opens the system browser, the provider sends the browser to a fixed callback, and the app trades a one-time code for a session. The **native token endpoint** takes the ID token that the Google and Apple SDKs hand a mobile app.

Every flow ends the way a password sign-in does: a Sanctum token response, or a [two-factor challenge](authentication.md#two-factor-challenge) when the account confirmed 2FA. Throughout this document `{prefix}` is `config('magic-starter.route_prefix')`.

**Feature:** `Features::socialLogin()`. While it is off, no route in this document is registered except [Set a Password](#set-a-password).

> [!WARNING]
> A provider access token is never accepted. Asking a provider who owns an access token says nothing about which client it was issued to, so any app the user had signed in to could replay it here. The package accepts an ID token checked against your configured audiences, or an authorization code redeemed with your own client secret.

---

<a name="requirements"></a>
## Requirements

The user model needs two traits:

```php
use AnilcanCakir\MagicStarter\Traits\HasSocialAccounts;
use AnilcanCakir\MagicStarter\Traits\NormalizesEmail;

class User extends Authenticatable
{
    use HasSocialAccounts;
    use NormalizesEmail;
}
```

`HasSocialAccounts` adds the `socialAccounts()` relation and `hasPassword()`. `NormalizesEmail` lower-cases an email on assignment, so `Bob@x.io` and `bob@x.io` cannot become two accounts. Add a `lower(email)` unique index as well, so the database refuses what the application missed.

Every lookup compares the lower-cased address, so rows stored before the package normalised them must be lower-cased too, or their owners can no longer sign in. The core migration `lowercase_user_emails.php` does that for `users`, `team_invitations` and `newsletter_subscribers`, and refuses with the colliding addresses when two rows differ only in case. An existing install copies it from `vendor/anilcancakir/magic-starter-laravel/database/migrations/` under a new timestamp and runs it before upgrading; the changelog entry of the release that introduced it says more.

Install the feature with `magic-starter:install --features=social-login`. It publishes two migrations: `make_password_nullable_on_users_table.php` (a social-only account has no password) and `create_social_accounts_table.php`. The deletion columns ship with the core migrations, see [Account Deletion](account-deletion.md).

---

<a name="provider-setup"></a>
## Provider Setup

Register the fixed callback URL in every provider console. It does not use the route prefix, so it never moves with a deploy:

```
https://api.example.com/magic-starter/social/{provider}/callback
```

`{provider}` is `google`, `github`, `microsoft` or `apple`. The callback accepts `GET` and, for Apple's `form_post`, `POST`.

### Google, GitHub and Microsoft

Add the keys to `config/services.php`. `redirect` is the absolute callback URL from above:

```php
'google' => [
    'client_id' => env('GOOGLE_CLIENT_ID'),
    'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    'redirect' => 'https://api.example.com/magic-starter/social/google/callback',
],

'github' => [
    'client_id' => env('GITHUB_CLIENT_ID'),
    'client_secret' => env('GITHUB_CLIENT_SECRET'),
    'redirect' => 'https://api.example.com/magic-starter/social/github/callback',
],

'microsoft' => [
    'client_id' => env('MICROSOFT_CLIENT_ID'),
    'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
    'redirect' => 'https://api.example.com/magic-starter/social/microsoft/callback',
    'tenant' => env('MICROSOFT_TENANT', 'common'),
],
```

- **Google:** create a web OAuth client and register the callback as an authorized redirect URI. For native sign-in, put that same web client id in `MAGIC_STARTER_SOCIAL_GOOGLE_AUDIENCES`: an ID token is accepted only when its audience is on that list.
- **GitHub:** create an OAuth app and set its authorization callback URL.
- **Microsoft:** register the app in Entra with the **Web** platform and add the callback as a redirect URI. The package wires the Microsoft Socialite driver itself while the feature is on, so no `SocialiteWasCalled` listener is needed.

### Apple

Apple is configured through `magic-starter.social.apple.*` rather than `services.apple`, because the package signs Apple's client secret itself:

| Config key | Env | Value |
|------------|-----|-------|
| `team_id` | `MAGIC_STARTER_APPLE_TEAM_ID` | Your Apple Developer Team ID. |
| `key_id` | `MAGIC_STARTER_APPLE_KEY_ID` | The ID of the Sign in with Apple key. |
| `private_key` | `MAGIC_STARTER_APPLE_PRIVATE_KEY` | The `.p8` key, as a file path or the PEM text. |
| `bundle_id` | `MAGIC_STARTER_APPLE_BUNDLE_ID` | The app's bundle ID; the native client. |
| `services_id` | `MAGIC_STARTER_APPLE_SERVICES_ID` | The Services ID; the browser flow runs as this client. |

Register the callback URL as a return URL of the Services ID. List the client ids whose ID tokens you accept in `MAGIC_STARTER_SOCIAL_APPLE_AUDIENCES`. Without `services_id`, the browser flow answers `platform_not_configured` for Apple.

`team_id`, `key_id` and `private_key` sign the client secret, so only the code exchange and the revocation of a grant need them. Verifying an Apple ID token needs no signing key: it is checked against Apple's published keys and your audiences.

---

<a name="configuration"></a>
## Configuration

Everything else lives under `social` in `config/magic-starter.php`:

| Key | Env | Default | Purpose |
|-----|-----|---------|---------|
| `providers` | `MAGIC_STARTER_SOCIAL_PROVIDERS` | `google,apple,github,microsoft` | Allowlist. Others answer `provider_not_supported`. |
| `redirects.ios` | `MAGIC_STARTER_SOCIAL_IOS_REDIRECT` | `null` | Where the browser lands for `platform=ios`. A custom scheme is fine. |
| `redirects.android` | `MAGIC_STARTER_SOCIAL_ANDROID_REDIRECT` | `null` | Where the browser lands for `platform=android`. Use an https App Link. |
| `redirects.web` | `MAGIC_STARTER_SOCIAL_WEB_REDIRECT` | `null` | Where the browser lands for `platform=web`. |
| `redirects.landing` | `MAGIC_STARTER_SOCIAL_LANDING_REDIRECT` | `null` | Where the browser lands for `platform=landing`: an https page on your own site that runs the flow itself. |
| `audiences.google` | `MAGIC_STARTER_SOCIAL_GOOGLE_AUDIENCES` | empty | Comma-separated client ids accepted as an ID token audience. |
| `audiences.apple` | `MAGIC_STARTER_SOCIAL_APPLE_AUDIENCES` | empty | Same, for Apple. |
| `cache_store` | `MAGIC_STARTER_SOCIAL_CACHE_STORE` | app default | Cache store for flow state, codes and tickets. An empty value counts as unset. |
| `state_ttl` | `MAGIC_STARTER_SOCIAL_STATE_TTL` | `600` | Seconds a started flow stays valid. |
| `code_ttl` | `MAGIC_STARTER_SOCIAL_CODE_TTL` | `60` | Seconds the one-time code can be exchanged. |
| `link_ticket_ttl` | `MAGIC_STARTER_SOCIAL_LINK_TICKET_TTL` | `300` | Seconds a link ticket can start a connect. |
| `confirmation_ttl` | `MAGIC_STARTER_SOCIAL_CONFIRMATION_TTL` | `600` | Seconds a step-up confirmation token can be spent. |

A platform with no redirect target is refused with `platform_not_configured`. The target comes only from config, so nothing a request carries can choose where a code is sent.

Android and iOS have separate targets because they need different ones. Any Android app can register the same custom scheme, and the system may hand it the browser's return, so another app can swallow the sign-in. An https App Link opens only the app that owns the domain. The code stays bound to your PKCE verifier, so an interceptor cannot redeem it, but it can still break the sign-in. On iOS, `ASWebAuthenticationSession` delivers the return only to the app that started it, so a custom scheme is safe. The package logs a warning at boot when the Android target is set and is not an https URL.

`landing` is for a page on your own site that signs a visitor in before the app opens, such as a marketing page whose buttons start the provider flow with a same-window redirect. The page makes its own PKCE pair, keeps the verifier in the tab (`sessionStorage`), navigates to the redirect endpoint with `platform=landing`, and on its return reads `code` or `error` from the query, removes them from the address with `history.replaceState` before anything else runs, and posts the code and verifier to the exchange. The route needs no cookie or session, but the exchange is a cross-origin request when the page is not on the API's origin, so the host's CORS allowance applies. Register the provider's callback as before: it stays the package's `/magic-starter/social/{provider}/callback`, and the host that served the redirect request is the host the provider is told, so start the flow on the host registered in the provider's console.

---

<a name="browser-flow"></a>
## Browser Flow

Three steps: redirect, callback, exchange. All routes carry `throttle:magic-starter-auth-social` (see [Rate Limiters](../architecture/service-provider.md#rate-limiters)).

The app first creates a PKCE pair. `code_verifier` is a random string of 43 to 128 characters from `A-Z a-z 0-9 . _ ~ -`. `challenge` is `base64url(sha256(code_verifier))` without padding, exactly 43 characters. The one-time code the flow ends in is bound to that challenge, so a code intercepted on its way back to the app is worthless without the verifier.

### 1. Redirect

**Endpoint:** `GET {prefix}/auth/social/{provider}/redirect`

| Query | Rules |
|-------|-------|
| `platform` | Required. `ios`, `android`, `web` or `landing`. Picks the redirect target. |
| `challenge` | Required. 43 base64url characters. |
| `ticket` | Optional. A [link ticket](#connect-a-provider); makes the flow a connect. |
| `intent` | Optional. Only `confirm`, a [step-up](#step-up-confirmation) re-authentication. Cannot be combined with `ticket`. |

The answer is a `302` to the provider. With neither `ticket` nor `intent` the flow is a sign-in. A refusal answers JSON, because nothing is recorded yet that could send the browser back to the app:

| Status | Code | Cause |
|--------|------|-------|
| 404 | `provider_not_supported` | Unknown provider, or not on the allowlist. |
| 422 | `platform_not_configured` | No redirect target for the platform, or the provider is not configured. |
| 422 | `flow_expired` | The ticket is unknown, expired, already used, or was taken for another provider or challenge. |
| 422 | none | Validation error in the standard `message` and `errors` shape. |

### 2. Callback

**Endpoint:** `GET|POST /magic-starter/social/{provider}/callback`

The provider sends the browser here. The route has no prefix and joins no middleware group (Apple's cross-site `form_post` carries no CSRF token), and the flow it finishes lives in the state recorded at the redirect, not in a session.

The browser is then sent with a `302` to the configured target, with the outcome in the query string and `Referrer-Policy: no-referrer` and `Cache-Control: no-store` on the response:

```
myapp://auth/social?code=Zk3...
myapp://auth/social?error=social_email_taken
```

With [link confirmation](#link-confirmation), `error=social_link_confirmation_required` comes together with a `code` to exchange.

No token is ever placed in a URL. `error` is one of `flow_expired`, `invalid_identity` (the user declined, or the provider vouched for nobody) or a sign-in refusal: `social_email_taken`, `social_account_taken`, `provider_email_missing`. When there is no target to send the browser to, the same refusal answers as JSON with `code`.

### 3. Exchange

The app trades the code for what the flow concluded.

**Endpoint:** `POST {prefix}/auth/social/exchange`

```json
{
  "code": "Zk3...",
  "code_verifier": "the-43-to-128-char-verifier"
}
```

The code is single use and is spent before anything else. What comes back depends on the intent the flow was started with.

**Sign-in (200).** The same shape as the [Login](authentication.md#login) success response:

```json
{
  "data": {
    "user": { "..." },
    "token": "1|abc123..."
  },
  "message": "Login successful"
}
```

When the account confirmed 2FA the answer is the challenge instead, and the app finishes it at `auth/two-factor-challenge`:

```json
{
  "two_factor": true,
  "two_factor_token": "eyJpdiI6..."
}
```

Signing in while an account deletion is scheduled cancels it, and `data.deletion_cancelled` is `true`. See [Account Deletion](account-deletion.md).

**Connect (200).** Requires the caller's bearer token, and it must belong to the ticket's user:

```json
{
  "data": {
    "provider": "github",
    "email": "user@example.com"
  }
}
```

**Confirm (200).** Requires the caller's bearer token:

```json
{
  "data": {
    "confirmation_token": "c0nf1rm..."
  }
}
```

**Errors:**

| Status | Body | Cause |
|--------|------|-------|
| 422 | `code: flow_expired` | The code is unknown, expired, already used, issued before the account was [claimed](#claiming-an-unverified-account) or its password reset, or the verifier does not match. |
| 401 | `message` | A connect or confirm without a valid bearer, or one for another user. |
| 403 | `code: invalid_identity` | A confirm for an identity that is not linked to the caller, or whose link the provider revoked. |
| 409 | `code` | A connect refused: `social_account_taken`. |
| 409 | `code: social_link_confirmation_required` | A sign-in waiting for a [mailed confirmation](#link-confirmation). |

Every coded refusal has the shape `{"message": "...", "code": "..."}`, and `message` is translated.

---

<a name="native-token-endpoint"></a>
## Native Token Endpoint

A mobile app that uses the Google or Apple SDK already holds an ID token, so it skips the browser.

**Endpoint:** `POST {prefix}/auth/social/{provider}/token`

**Providers:** `google` and `apple` only. GitHub and Microsoft answer 404.

```json
{
  "id_token": "eyJhbGciOi...",
  "nonce": "raw-nonce",
  "authorization_code": "c1a2b3...",
  "intent": "signin"
}
```

| Field | Type | Rules |
|-------|------|-------|
| `id_token` | string | Required. Max 8192 characters. |
| `nonce` | string | Required for Apple, prohibited for Google. The raw nonce whose `sha256` the client gave Apple. |
| `authorization_code` | string | Apple only, optional. Redeemed for the refresh token that deleting the account revokes. A failed redemption never blocks the sign-in. |
| `intent` | string | Optional. `signin` (default), `connect` or `confirm`. |

The token is the whole credential, so it is accepted only after its signature, issuer, audience (from `audiences.*`), expiry and, for Apple, nonce check out, and only once: a token or Apple nonce seen before is a replay and is refused.

A `signin` answers like the [exchange](#3-exchange) sign-in, 2FA challenge included. `connect` answers `{data: {provider, email}}` and `confirm` answers `{data: {confirmation_token}}`; both need the caller's bearer token and are refused with 401 without it, before the ID token is spent. A `connect` also re-confirms the caller, see [Step-Up Confirmation](#step-up-confirmation).

| Status | Code | Cause |
|--------|------|-------|
| 401 | `invalid_identity` | The ID token of a `signin` failed a check. With `APP_DEBUG=true` the response adds `error` with the reason. |
| 403 | `invalid_identity` | The ID token of a `connect` or a `confirm` failed a check: the caller's bearer is good, so it is no 401. `error` is added as above. |
| 503 | `provider_unavailable` | The provider's key set could not be fetched, or the provider answered without keys. The token is not at fault; retry later. |
| 404 | `provider_not_supported` | The provider is not on the allowlist. |
| 403 | `invalid_identity` | A confirm for an identity not linked to the caller. |
| 409 | `social_email_taken`, `social_email_unverified`, `provider_email_missing`, `social_account_taken` | The identity may not sign in or connect, see below. |
| 409 | `social_link_confirmation_required` | The address was mailed a [confirmation link](#link-confirmation). |
| 422 | `step_up_required` | A `connect` without a live [step-up proof](#step-up-confirmation). |

Only an unreachable provider is reported as an outage. A configuration error, such as a missing audience, is not: it fails loudly on the server instead of telling the app to retry.

---

<a name="accounts-and-identity"></a>
## Accounts and Identity

An identity is the provider's stable subject, never the email: Google `sub`, Apple `sub`, GitHub numeric id, Microsoft `oid` within its `tid`. The resolver works in this order:

1. A linked identity signs in as its user, whatever address the provider reports now.
2. An unlinked identity whose email already belongs to an account is refused with `social_email_taken` and never linked without the owner's say (see [Link Confirmation by Mail](#link-confirmation)). A provider's email claim does not prove the person owns that account; the owner signs in and connects the provider from their profile. The one exception is an [unverified account](#claiming-an-unverified-account), which a provider-verified identity claims.
3. An identity with no email is refused with `provider_email_missing`.
4. Otherwise a new account is created, with no password.

Further rules:

- Microsoft emails are never treated as verified.
- One account links at most one identity per provider, and an identity belongs to one account (`social_account_taken`).
- Apple refresh tokens are stored encrypted, and revoked at Apple on disconnect and on account deletion.
- The user resource gains `social_accounts` (`provider`, `email_at_link`, `created_at`, `revoked_at`) and `deletion_scheduled_at`. `has_password` is published for every account, with or without social login, so a client can offer "set a password" instead of "change password".

<a name="provisional-links"></a>
### Provisional links

A provider that does not verify an email lets someone register an address that is not theirs and wait for the real owner to arrive (pre-account hijacking). So a link is provisional (`social_accounts.owner_confirmed = false`) in two cases:

- it is created together with a new account from an **unverified** provider email (Microsoft's always are);
- it is added while the account's address is unverified, or while the account still holds another provisional link.

When the mailbox owner completes a password reset or an email verification, the provisional links are deleted, Apple grants are revoked, and every token of the account is revoked. The owner signs in with the password they just set, and whoever held the identity is locked out. A confirmed link stays, with one exception: a password reset of an account whose address is unproven removes the confirmed links too, because they were confirmed under an earlier address. The person connects the provider again from the profile.

<a name="claiming-an-unverified-account"></a>
### Claiming an unverified account

A password registration proves nothing about the address either, so someone can register the owner's address with a password of their own. The owner then meets `social_email_taken` on every provider, and often has no idea the account exists.

When the user model implements `MustVerifyEmail`, the account's address is still unverified, and the provider vouches for exactly that address, the sign-in claims the account instead of refusing it. A provider-verified email proves control of the mailbox the same way a password reset does. In one transaction, under a lock on the user row, the claim:

- removes the password and rotates the remember token, which also ends every sign-in still under way: a [sign-in handoff](sign-in-handoff.md) code, a one-time code of this flow or a two-factor challenge issued before the claim answers as an expired one, and a request that was already running can no longer change a credential or get a token;
- revokes every token issued so far, deletes the account's approved device codes when `Features::deviceCode()` is on, and removes the phone, since an OTP sign-in finds the account by it once `Features::phoneOtp()` is on;
- deletes the provisional links, so a provider account the pre-registrant linked cannot hold that provider's one slot;
- deletes the account's `push_devices` rows, so the pre-registrant's devices get no more [pushes](notifications.md#where-a-push-goes);
- links the identity as confirmed and marks the address verified. The package's `MustVerifyEmail` trait fires `Verified`; Laravel's own trait does not.

Apple grants of the deleted links are revoked after the commit. The owner keeps the account's teams and data, and can set a password from the profile.

The claim does not touch OneSignal, because a subscription deleted there may not come back on the owner's own phone. The device leaves the account's alias when its next request answers 401 and it signs out; the Magic Starter Flutter app does this, and a client of your own has to. A push to the user goes to registered devices only, so it does not depend on that; one your notification addresses to an alias itself does.

A session of your own web guard is not the package's to end. When your application signs people in with one, end the account's sessions in a listener for [`UnverifiedAccountClaimed`](#claimed-account-data), with the `database` session driver by deleting its rows in `sessions`.

> [!NOTE]
> The sign-in is still refused with `social_email_taken` when the account's address is verified, when the user model does not implement `MustVerifyEmail`, when the provider does not vouch for the email (Microsoft), when the stored address is only a lookalike of the vouched one (MySQL's default collation holds `gmàil.com` equal to `gmail.com`), when the account holds a confirmed link (a provider already proved an owner, so the address was verified once and has since changed), and when `Features::twoFactorAuthentication()` is on and the account confirmed a second factor: a sign-in never skips it, and a password reset by the same mailbox owner would still meet the challenge. With the package's trait a guest counts as verified and is never claimed.

<a name="claimed-account-data"></a>
### Data the first registrant saved

A claim keeps the teams and whatever the first registrant saved in your own tables. Often that is the owner's own data: they signed up with a password, never opened the verification mail, and now sign in with Google or an emailed code. It can also belong to somebody who typed in an address that is not theirs. The package cannot tell the two apart, so do not delete it at the claim. Either keep sensitive data out of an unverified account, with Laravel's `verified` middleware on the routes that save it, or set the rows aside at the claim and ask the person, without showing what the rows hold, whether to bring them back.

`AnilcanCakir\MagicStarter\Events\UnverifiedAccountClaimed` is the point to set them aside. `$event->via` is the provider's name (`google`), or `otp` when an [emailed one-time code](authentication.md#otp-unverified-accounts) claimed the account.

```php
use AnilcanCakir\MagicStarter\Events\UnverifiedAccountClaimed;
use Illuminate\Support\Facades\Event;

// `set_aside_at` is a column of your own; the app lists only rows where it is null.
Event::listen(UnverifiedAccountClaimed::class, function (UnverifiedAccountClaimed $event): void {
    Bookmark::query()
        ->where('user_id', $event->user->getAuthIdentifier())
        ->update(['set_aside_at' => now()]);
});
```

It fires once per claim, after the removals above and before the identity is linked and the address marked verified. `$event->user` carries the claimant's own address, and its row is locked. To change the user, change and save `$event->user` itself: an emailed code and the native token endpoint answer from that instance, so a change made through another one is stored but the answer shows the old values. A sign-in that claims nothing dispatches nothing.

> [!WARNING]
> The event is dispatched synchronously, inside the claim's transaction, and a queued listener is not supported. Only database writes on the claim's connection, the default one, roll back with it. Put file changes and network calls in `DB::afterCommit()`: another listener may throw, and linking the identity comes after the event and can still refuse the sign-in.

A listener that throws rolls the claim back, so the account keeps its password, tokens and unverified address, and the sign-in fails with a 500. Trying again needs a fresh credential:

| Sign-in | What is spent |
|---------|---------------|
| Browser flow | The state. The 500 is what the browser shows at the callback; it does not return to the app, which has to start a new flow. |
| Native token endpoint | The Google ID token or the Apple nonce. The client asks the SDK for a new ID token, with a new nonce for Apple. |
| Emailed code | The code. The person asks for a new one. |

A **password reset** by the mailbox owner is not a claim and does not dispatch the event. It replaces the password, rotates the remember token, revokes every token, and deletes the approved device codes and the [provisional links](#provisional-links), or every linked provider while the address is unproven. To treat the data the same way there, listen for Laravel's `Illuminate\Auth\Events\PasswordReset` and act only while `$event->user->hasVerifiedEmail()` is false. The reset does not verify the address, so the check holds again on the next reset, and a later provider or emailed-code sign-in still claims the account and removes the password just set. That event runs after the new password is saved and outside a transaction, so a listener that throws does not undo the reset.

---

<a name="link-confirmation"></a>
## Link Confirmation by Mail

Someone who signed up with a password and later presses "Continue with Google" is refused with `social_email_taken` and has to connect the provider from the profile. With `social-link-confirmation` on, the address is mailed a link instead; confirming it connects the provider and lets the device that signed in finish.

```php
// config/magic-starter.php
'features' => [
    \AnilcanCakir\MagicStarter\Features::socialLogin(),
    \AnilcanCakir\MagicStarter\Features::socialLinkConfirmation(),
],
```

Install it with `magic-starter:install --features=social-login,social-link-confirmation` (or publish `create_social_link_confirmations_table.php`), migrate, and run a queue worker and the scheduler.

| Endpoint | Auth | Does |
|:---------|:-----|:-----|
| `POST {prefix}/auth/social-link/session` | the `handle` | Swaps the handle for a session once the link was confirmed. |
| `POST {prefix}/auth/social-link/resend` | the `handle` | Mails a new link. |
| `GET {prefix}/auth/social-link/confirm/{id}/{hash}` | the signed link | Shows a page with a confirm button. Changes nothing. |
| `POST {prefix}/auth/social-link/confirm/{id}/{hash}` | the signed link | Connects the provider, once. |

The route names are `magic-starter.social-link.session`, `magic-starter.social-link.resend`, `magic-starter.social-link.show` and `magic-starter.social-link.confirm`.

### When the mail goes out

Only where the sign-in would be refused with `social_email_taken`: the provider verified the address, an account holds exactly that address, it cannot be [claimed](#claiming-an-unverified-account), and it has proved the address itself (`email_verified_at` is set and it is no guest). Confirming joins the provider to the account as it is, so an account nobody proved keeps `social_email_taken` and gets no mail; an application that never verifies addresses therefore sends none for them. With the feature on, a changed address on `PUT user/profile` loses its `email_verified_at`, as it does with `email-otp`. An `email_verified_at` left on an address changed before the feature was on, without `email-verification` or `email-otp`, or with `email-verification` and a user model that does not implement `MustVerifyEmail`, still counts: clear it on such accounts before turning the feature on. Everything before that stays: a linked identity signs in, an unverified account is claimed, a new identity gets its account and token at once. An account that already has another identity of the same provider has no place for a second one, so it keeps `social_email_taken` and gets no mail.

> [!IMPORTANT]
> With the feature on, an identity that is not linked yet and whose address the provider did **not** verify is refused with `social_email_unverified`, whether or not an account holds the address. No mail is sent, and no account is created for it. Microsoft never verifies an address.

### The answer

The native token endpoint and the browser exchange answer **409**:

```json
{
  "message": "An account with this email already exists. Open the link we email you to connect it.",
  "code": "social_link_confirmation_required",
  "data": {
    "handle": "9Qm...",
    "email": "user@example.com",
    "expires_at": "2026-01-01T12:00:00.000000Z",
    "retry_after": 60
  }
}
```

`retry_after` is the seconds until a resend can mail again. Keep the `handle` in the app: it is what turns into a session, and only on this device.

In the browser flow the callback redirects with both `error=social_link_confirmation_required` and a one-time `code`, and nothing else. Exchange that `code` with your `code_verifier` as usual to receive the answer above. A client that only reads `error` still shows a truthful sentence.

```
myapp://auth/social?error=social_link_confirmation_required&code=Zk3...
```

There is one open confirmation per account and provider identity. A second sign-in gets a new `handle`, the earlier one stops working, and the mail is not sent again until the wait has passed.

### Waiting for the session

**Endpoint:** `POST {prefix}/auth/social-link/session`, body `{"handle": "9Qm..."}`

Ask when the app returns to the foreground, or on an interval of a few seconds: one network address may ask 30 times a minute.

| Status | Body | Meaning |
|:-------|:-----|:--------|
| 200 | the [exchange](#3-exchange) sign-in shape, or the two-factor challenge | Connected. The handle is spent. |
| 409 | `code: social_link_unconfirmed` | The link was not confirmed yet. |
| 422 | `code: social_link_handle_invalid` | Unknown, spent or expired handle, or the account or link changed. Start over. |
| 403 | `code: account_suspended` | The account is [suspended](../guides/account-suspension.md). |

### Resending

**Endpoint:** `POST {prefix}/auth/social-link/resend`, body `{"handle": "9Qm..."}`

A link mailed before stops working; the expiry stays.

| Status | Body |
|:-------|:-----|
| 202 | `{"message": "...", "data": {"handle", "email", "expires_at", "retry_after"}}` |
| 429 | `{"message": "...", "code": "social_link_resend_too_soon", "data": {"retry_after": 42}}` with a `Retry-After` header |
| 422 | `code: social_link_handle_invalid`, once nothing waits |

Every route here is also limited per network address, and that 429 carries only a `message` and the `Retry-After` header: read `data.retry_after` when it is there and the header otherwise. An address that reached its mails of the day still gets the 409 or 202 of a sent mail, with a long `retry_after`.

### The mailed link

The mail names the provider and says that nothing happens unless the person confirms. It is translated (`en`, `tr`) and overridable through `lang/vendor/magic-starter/<locale>/mail.php`, key `social_link`.

A GET changes nothing, because mail scanners open links. With `magic-starter.frontend_url` set, the link opens your client:

```
https://app.example.com/auth/confirm-social-link?id=...&hash=...&expires=...&signature=...
```

That page says "confirm only if you just tried to sign in" beside its button, since the mail also reaches somebody whose address another person's provider account carries. On a press it posts to `POST {prefix}/auth/social-link/confirm/{id}/{hash}?expires=...&signature=...` with `Accept: application/json`. Without a frontend URL the link is the API's own, which renders a page with the button.

| Status | Body | Meaning |
|:-------|:-----|:--------|
| 200 | `{"data": null, "message": "..."}` | Connected. No token: the session goes to the device that signed in. |
| 403 | `{"message": "Invalid signature."}`, without a `code` | The signature is wrong or expired. |
| 403 | `code: account_suspended` | Nothing was connected. |
| 409 | `code: social_account_taken` | The identity, or the account's place for that provider, was taken meanwhile. |
| 422 | `code: social_link_invalid` | Used, replaced, or the account changed since the mail. |

A password change, a password reset and an email change end the open confirmations of the account. The account's [second factor](two-factor-authentication.md) is asked before the session gets a token, and a sign-in during a scheduled deletion cancels it as every sign-in does.

The lifetime and limits are the `social_link_confirmation` [config keys](../getting-started/configuration.md), and `magic-starter:social-links:prune` deletes expired rows hourly.

---

<a name="sign-up-fields"></a>
## Sign-Up Fields

An app that asks for something on its sign-up page, such as a referral code, sends it with the social sign-in: in the body of `POST {prefix}/auth/social/{provider}/token`, or of `POST {prefix}/auth/social/exchange` in the browser flow. When that request signs in an account the flow has just created, the package dispatches `UserRegisteredFromProvider` with `$event->user`, `$event->provider` and `$event->request`.

```php
use AnilcanCakir\MagicStarter\Events\UserRegisteredFromProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;

Event::listen(UserRegisteredFromProvider::class, function (UserRegisteredFromProvider $event): void {
    $validator = Validator::make(
        ['referral_code' => $event->request->input('referral_code')],
        ['referral_code' => ['required', 'string', 'max:32', 'exists:referral_codes,code']],
    );

    if ($validator->fails()) {
        return;
    }

    // `referred_by_code` is a column of your own.
    $event->user->forceFill(['referred_by_code' => $validator->validated()['referral_code']])->save();
});
```

> [!WARNING]
> The fields come from an unauthenticated client, and the package neither validates nor stores them. Validate every value you read, and never take an attribute name from the request.

It fires at most once per created account, before the sign-in response is built:

| Flow | Fires |
|:-----|:------|
| Native token endpoint | With the token request. |
| Browser flow | With the exchange request, once the code is redeemed with its verifier. The redirect and callback carry none of your fields. |

It does not fire for a linked account, a [claimed account](#claiming-an-unverified-account), a connect or a confirm, or for the second of two first sign-ins racing each other. A browser flow whose code is never redeemed, or a request that fails after creating the account, fires nothing, and the next sign-in finds a linked account, so it fires nothing either. A password sign-up does not fire it: its fields reach `CreatesUsers`, see [Fields of Your Own](profile.md#fields-of-your-own).

- The listener runs synchronously. It cannot be queued, because the request cannot be serialised: queue a job with the values you read.
- What it throws is reported through `report()` and the person is still signed in, since the account exists and the ID token or code is spent. Listeners registered after it do not run. An exception Laravel does not report, such as a `ValidationException`, an `HttpException` or a `ModelNotFoundException`, leaves no trace, so use `Validator::fails()` as above: `validate()` would fail silently.
- A reported `QueryException` carries the values it bound. Catch database errors in the listener when a field must not reach your log.
- With Laravel 13's `FormRequest::failOnUnknownFields()` on, both requests refuse a field of yours with a 422, so leave it off to send one.
- On the native Apple endpoint a field named `user` is removed before the event: give yours another name.
- Overriding `CreatesUsersFromProvider` needs nothing, as long as it answers only with accounts it created and throws when it loses a race. An override of `ResolvesSocialUsers` keeps the event by delegating to `ResolveSocialUser` with the same `Request` instance and answering with the user it returned.

---

<a name="connect-a-provider"></a>
## Connect a Provider

A signed-in user links a provider from their profile. The ticket carries the caller's identity into the browser without the bearer token ever reaching it.

**Endpoint:** `POST {prefix}/user/social-accounts/link-ticket`

**Middleware:** `auth:sanctum`, `throttle:magic-starter-auth-social`, `throttle:magic-starter-identity-check`

```json
{
  "provider": "github",
  "challenge": "base64url-sha256-of-the-verifier",
  "password": "CurrentSecret123"
}
```

A linked identity is a new way into the account, so the caller re-confirms first. An account with a password sends `password`; a password-less one sends `code` or `confirmation_token` instead, see [Step-Up Confirmation](#step-up-confirmation).

```json
{
  "data": {
    "ticket": "t1ck3t..."
  }
}
```

The ticket is single use, expires after `link_ticket_ttl`, and is bound to the user, the provider and the challenge. It travels in the response body only. The app then starts the [redirect](#1-redirect) with `ticket=<ticket>` and the same `challenge`, and finishes at the [exchange](#3-exchange) with its bearer token. A native app can instead post the provider's ID token to the [token endpoint](#native-token-endpoint) with `intent=connect`, with the same proof beside it.

An unknown provider answers 404 `provider_not_supported`.

---

<a name="disconnect-a-provider"></a>
## Disconnect a Provider

**Endpoint:** `DELETE {prefix}/user/social-accounts/{provider}`

**Middleware:** `auth:sanctum`, `throttle:magic-starter-auth-social`

Answers `204` with no body. The Apple grant is revoked after the unlink commits; a failed revocation is reported and does not undo it.

| Status | Code | Cause |
|--------|------|-------|
| 422 | `last_login_method` | The user has no password and this is their last active provider. The server holds this line whatever the client shows. |
| 404 | none | The user has no such link. |

A link the provider revoked no longer counts as a sign-in method.

---

<a name="set-a-password"></a>
## Set a Password

A social-only account has no current password to change, so it sets its first one here. The route is registered without the social-login feature too, because a guest has no password either. An account a [one-time code created](./authentication.md#otp-account-creation) proves itself with [another code](./authentication.md#otp-confirm-identity).

**Endpoint:** `POST {prefix}/user/password/set`

**Middleware:** `auth:sanctum`, `throttle:magic-starter-auth-social`, `throttle:magic-starter-identity-check`

```json
{
  "password": "NewSecret123",
  "password_confirmation": "NewSecret123",
  "confirmation_token": "c0nf1rm..."
}
```

A first password is a new way into the account, so the caller steps up with `code` (a TOTP code, when 2FA is confirmed) or `confirmation_token`; a guest without a password passes. See [Step-Up Confirmation](#step-up-confirmation). The password follows the same rules as a [password change](profile.md): at least 8 characters with letters, numbers and mixed case, and it must be confirmed. The answer is `200` with `{"data": null, "message": "..."}`. An account that already has a password is refused with 422 `password_already_set`.

`PUT {prefix}/user/password` on a password-less account answers 422 `password_not_set`. Use this endpoint instead.

---

<a name="step-up-confirmation"></a>
## Step-Up Confirmation

Sensitive endpoints re-confirm the caller. An account with a password sends `password`, exactly as before, and a guest without a password still passes. Any other password-less account sends one of:

| Field | Accepted when |
|-------|---------------|
| `code` | A TOTP code, when 2FA is confirmed on the account. |
| `confirmation_token` | A single-use token from the `confirm` intent, through the [browser flow](#1-redirect) (`intent=confirm`) or the [native endpoint](#native-token-endpoint), or from a [one-time code](authentication.md#otp-confirm-identity). |

The proofs each endpoint accepts:

| Endpoint | Account with a password | Password-less account |
|----------|-------------------------|-----------------------|
| `POST {prefix}/two-factor-authentication`, `DELETE {prefix}/two-factor-authentication` | `password` | `code` or `confirmation_token` |
| `POST {prefix}/two-factor-recovery-codes/show`, `POST {prefix}/two-factor-recovery-codes` | `password` | `code` or `confirmation_token` |
| `DELETE {prefix}/sessions/{token}`, `DELETE {prefix}/sessions/other` | `password` | `code` or `confirmation_token` |
| `DELETE {prefix}/user` | `password` | `code` or `confirmation_token` |
| `POST {prefix}/user/social-accounts/link-ticket` | `password` | `code` or `confirmation_token` |
| `POST {prefix}/auth/social/{provider}/token` with `intent=connect` | `password` | `code` or `confirmation_token` |
| `POST {prefix}/user/password/set` | refused with 422 `password_already_set` | `code` or `confirmation_token` |

On the token endpoint only a `connect` carrying a bearer is stepped up; a sign-in or a `confirm` needs no proof. A code is judged on its own, so a mistyped code is reported as one instead of spending a token sent beside it. A confirmation token is consumed only when nothing else in the request failed.

Without a live proof the answer is 422:

```json
{
  "message": "Please confirm your identity to continue.",
  "code": "step_up_required",
  "accepts": ["code", "confirmation_token"],
  "errors": {
    "code": ["Please confirm your identity to continue."],
    "confirmation_token": ["Please confirm your identity to continue."]
  }
}
```

`accepts` names the proofs this account can send; `code` is absent when 2FA is not confirmed.

---

<a name="apple-notifications"></a>
## Apple Notifications

Apple posts server-to-server notifications when a user stops using Sign in with Apple for your app, deletes their Apple Account, or toggles mail forwarding. Register this URL as the notification endpoint of your Apple app:

**Endpoint:** `POST /magic-starter/social/apple/notifications`

The route has no prefix and no middleware. The JWS signature is the only credential and is verified before anything is read. A payload that fails verification answers 400 `{"message": "...", "code": "invalid_identity"}`. That includes a payload with no `iat`, or one issued more than 7 days ago, since a delivery id is remembered for 7 days and anything older could be a replay. Every verified payload answers 200, including an unknown subject, so Apple does not retry what no retry can fix.

| Event | Effect |
|-------|--------|
| `consent-revoked` | The link is kept with `revoked_at` set and signs nobody in. The stored refresh token is dropped and the user's sessions are revoked. The next sign-in with the same subject reactivates it. |
| `account-deleted` | As `consent-revoked`, and when Apple was the user's last [way in](account-deletion.md#ways-in) an [orphan deletion](account-deletion.md#grace-period) is scheduled. |
| Either, when the link was removed while the notification was processed | Nothing. The account is not signed out and no deletion is scheduled. |
| `email-enabled`, `email-disabled` | `email_at_link` is updated to the relay address. |

---

<a name="error-codes"></a>
## Error Codes

Every code is a key of `lang/en/social.php`, and its sentence is translated. A client switches on `code`, not on `message`.

| Code | Meaning |
|------|---------|
| `social_email_taken` | An account with this email exists and cannot be [claimed](#claiming-an-unverified-account). Sign in and connect the provider from the profile. |
| `social_email_unverified` | With [`pending-sign-up`](authentication.md#pending-sign-up) or [`social-link-confirmation`](#link-confirmation) on, the provider has not verified the email of an identity that is not linked yet. The answer is the same whether or not an account holds it. Sign up with the email address instead. |
| `social_link_confirmation_required` | The address has an account and was mailed a [confirmation link](#link-confirmation). |
| `social_link_resend_too_soon` | A new confirmation mail was asked for before `retry_after` passed (429). |
| `social_link_unconfirmed` | The mailed link was not confirmed yet. |
| `social_link_invalid` | The mailed link opens nothing: used, replaced, or the account changed. |
| `social_link_handle_invalid` | The handle opens nothing. Sign in again. |
| `social_account_taken` | The provider account is linked to another user, or the caller already holds another account of that provider. |
| `last_login_method` | The last sign-in method of a password-less account cannot be removed. |
| `provider_not_supported` | Unknown provider, or not on the allowlist. |
| `platform_not_configured` | No redirect target for the platform, or the provider is not configured. |
| `flow_expired` | The state, code or ticket is unknown, expired or already used. |
| `invalid_identity` | The provider's answer or ID token could not be verified. |
| `provider_email_missing` | The provider returned no email for a new account. |
| `password_already_set` | The account already has a password. |
| `password_not_set` | The account has no password to change; set one instead. |
| `step_up_required` | A sensitive action needs a `code` or `confirmation_token`. |
| `provider_unavailable` | The provider's key set could not be fetched, or came back without keys (503); retry later. |
| `owns_shared_teams` | Account deletion refused, see [Account Deletion](account-deletion.md). |
| `team_has_active_subscription` | Account or team deletion refused while a subscription is live. |
| `subscription_active` | Account deletion refused while a subscription bills the user directly. |
| `deletion_scheduled` | The account is scheduled for deletion; signing in again within the grace period cancels it. |
| `deletion_cancelled` | A sign-in cancelled a scheduled deletion. |

<a name="gotchas"></a>
## Gotchas

| Mistake | Fix |
|:--------|:----|
| Sending a provider access token | It is never accepted. Send an ID token checked against your configured audiences, or an authorization code. |
| Registering the callback under the route prefix | The callback is `/magic-starter/social/{provider}/callback` with no prefix, so it never moves with a deploy. |
| Leaving `HasSocialAccounts` or `NormalizesEmail` off the user model | Add both; the social flows need the relation and the lower-cased email. |
| Upgrading with two accounts whose emails differ only in case | `lowercase_user_emails.php` refuses and names the colliding addresses. Merge them first. |
| Calling `PUT user/password` on a social-only account | It answers `422 password_not_set`. Use `POST user/password/set`. |
| Switching on the error `message` | Switch on the machine `code`. |
| Joining the provider or signing in when the mailed link is opened | The link only connects, on a button press. The device that signed in asks `auth/social-link/session`. |
| Calling `validate()` in a `UserRegisteredFromProvider` listener | The `ValidationException` is neither reported nor sent to the client. Use `Validator::fails()`. |

<a name="related-documentation"></a>
## Related Documentation

- [Authentication](./authentication.md): the token response and the two-factor challenge every flow ends in.
- [Account Deletion](./account-deletion.md): the refusals and the grace period behind the deletion codes.
- [Sign-in Handoff](./sign-in-handoff.md): carrying a session into a browser.
- [Configuration](../getting-started/configuration.md): the `features` array and the user model.
