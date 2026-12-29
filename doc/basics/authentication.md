# Authentication

The Sanctum token endpoints for signing in, registering, signing out, resetting a password, guest sessions, one-time codes by phone or email and the two-factor challenge.

- [Quick Reference](#quick-reference)
- [Introduction](#introduction)
- [Login](#login)
- [Registration](#registration)
  - [Registering Without a Name](#registering-without-a-name)
  - [Registering With an Invitation](#registering-with-an-invitation)
- [Pending Sign-Up](#pending-sign-up)
  - [Endpoints](#pending-sign-up-endpoints)
  - [Proving the Address](#pending-sign-up-proof)
  - [Limits and Setup](#pending-sign-up-setup)
- [Logout](#logout)
- [Current User](#current-user)
- [Social Login](#social-login)
- [Password Reset](#password-reset)
- [Guest Authentication](#guest-authentication)
- [One-Time Codes](#one-time-codes)
  - [Account Creation](#otp-account-creation)
  - [Unverified Accounts](#otp-unverified-accounts)
  - [Confirming Identity with a Code](#otp-confirm-identity)
- [Two-Factor Challenge](#two-factor-challenge)
- [Switch Team](#switch-team)
- [Gotchas](#gotchas)
- [Related Documentation](#related-documentation)

<a name="quick-reference"></a>
## Quick Reference

Every path sits under `{prefix}`, the `route_prefix` config value (`api/v1` by default).

| Endpoint | Auth | Needs | Rate limit |
|:---------|:-----|:------|:-----------|
| `POST {prefix}/auth/login` | none | | 5 a minute per IP and email (per IP where only the phone signs in), 60 a minute per IP |
| `POST {prefix}/auth/register` | none | | 3 a minute per IP |
| `POST {prefix}/auth/pending-sign-up/resend` | handle | `pending-sign-up` | 30 an hour per IP, 10 mails a day per receiving address |
| `PUT {prefix}/auth/pending-sign-up` | handle | `pending-sign-up` | 30 an hour per IP, 10 mails a day per receiving address |
| `POST {prefix}/auth/pending-sign-up/session` | handle | `pending-sign-up` | 30 a minute per IP |
| `GET {prefix}/auth/pending-sign-up/verify/{id}/{hash}` | signed link | `pending-sign-up` | 30 a minute per IP |
| `POST {prefix}/auth/logout` | `auth:sanctum` | | none |
| `GET {prefix}/auth/user` | `auth:sanctum` | | none |
| `POST {prefix}/auth/forgot-password` | none | | 3 a minute per IP and email, 30 a minute per IP |
| `POST {prefix}/auth/reset-password` | none | | 3 a minute per IP and email, 30 a minute per IP |
| `POST {prefix}/auth/reset-password/check` | none | | 3 a minute per IP and email, 30 a minute per IP |
| `POST {prefix}/auth/guest` | none | `guest-auth` | 10 a minute per IP and device ID, 60 a minute per IP |
| `POST {prefix}/auth/guest/claim` | `auth:sanctum` | `guest-auth` | 10 a minute per IP and device ID, 60 a minute per IP |
| `POST {prefix}/auth/otp/send` | none | `phone-otp` or `email-otp` | 30 per 15 minutes per IP, 3 of them to one recipient; one per 30 seconds and 5 per 15 minutes per recipient |
| `POST {prefix}/auth/otp/verify` | none | `phone-otp` or `email-otp` | 30 a minute per IP; 5 guesses per IP for each code sent; 10 wrong guesses per code |
| `POST {prefix}/auth/two-factor-challenge` | none | `two-factor-authentication` | 5 a minute and 20 an hour per account, 30 a minute per IP |
| `PUT {prefix}/user/current-team` | `auth:sanctum` | `teams` | none |

A successful sign-in answers `{"data": {"user": {...}, "token": "1|abc..."}}`. Send the token on every later request as `Authorization: Bearer {token}`.

<a name="introduction"></a>
## Introduction

Magic Starter uses [Laravel Sanctum](https://laravel.com/docs/sanctum) for token-based API authentication. Every authenticated response returns a plain-text Bearer token that must be included in subsequent requests via the `Authorization` header:

```
Authorization: Bearer {token}
```

All authentication routes are registered under the configurable route prefix (`config('magic-starter.route_prefix')`). Throughout this document, `{prefix}` refers to that value. If no prefix is configured, routes are registered at the root.

The identity strategy is configurable. Magic Starter supports **email-based**, **phone-based**, or **dual-identity** login and registration. This is controlled by `config('magic-starter.auth.email')` and `config('magic-starter.auth.phone')`. When both are enabled, users may authenticate with either identifier.

Device information (IP address and user agent) is automatically stored on every issued token for session management purposes.

---

<a name="login"></a>
## Login

Authenticates a user by email or phone and password. When two-factor authentication is enabled for the user, returns a challenge token instead of the full auth response.

**Endpoint:** `POST {prefix}/auth/login`

**Middleware:** `throttle:magic-starter-auth-login`

**Rate Limit:** 5 requests per minute, keyed by IP + email, and 60 per minute per IP. Where only the phone signs in, 5 per minute per IP.

### Request Body

The identity field varies based on the configured authentication strategy:

**Email-only (default):**

```json
{
  "email": "user@example.com",
  "password": "secret123"
}
```

**Phone-only:**

```json
{
  "phone": "+905551234567",
  "password": "secret123"
}
```

**Dual-identity (email + phone enabled):**

Provide either `email` or `phone` -- at least one is required.

```json
{
  "email": "user@example.com",
  "password": "secret123"
}
```

| Field      | Type   | Rules                                                              |
|------------|--------|--------------------------------------------------------------------|
| `email`    | string | Required (or `required_without:phone` in dual mode). Valid email.  |
| `phone`    | string | Required (or `required_without:email` in dual mode). E.164 format. |
| `password` | string | Required.                                                          |
| `remember_me` | boolean | Optional. `true`, `false`, `1`, `0`, `"1"` or `"0"`; anything else answers 422. |

`remember_me: true` gives the token the `remember_me_expiration_minutes` lifetime instead of `token_expiration_minutes`; when that is `null` the token falls back to `token_expiration_minutes`. When both are `null` the token does not expire unless `sanctum.expiration` says so. See [Configuration](../getting-started/configuration.md).

With `token_idle_minutes` set, a token of any age that went unused for longer than that answers 401 as well. See [Idle Tokens](../getting-started/configuration.md#idle-tokens).

### Success Response (200)

```json
{
  "data": {
    "user": {
      "id": "9a8b7c6d-...",
      "name": "John Doe",
      "email": "user@example.com",
      "phone": null,
      "is_guest": false,
      "email_verified_at": "2025-01-01T00:00:00.000000Z",
      "requires_email_verification": false,
      "locale": "en",
      "timezone": "UTC",
      "profile_photo_url": null,
      "two_factor_enabled": false,
      "has_password": true,
      "identity_code_channel": null,
      "current_team": { "..." },
      "all_teams": [ "..." ],
      "created_at": "2025-01-01T00:00:00.000000Z",
      "updated_at": "2025-01-01T00:00:00.000000Z"
    },
    "token": "1|abc123..."
  },
  "message": "Login successful"
}
```

> [!NOTE]
> The `current_team` and `all_teams` fields are only present when the `teams` feature is enabled.

### Two-Factor Challenge Response (200)

When the user has 2FA enabled, the login endpoint returns a challenge token instead:

```json
{
  "two_factor": true,
  "two_factor_token": "eyJpdiI6..."
}
```

The client must then call the [Two-Factor Challenge](#two-factor-challenge) endpoint with this token.

### Error Response (401)

```json
{
  "message": "Invalid credentials"
}
```

An unknown email or phone, a wrong password and an account without a password get this one answer, for one hash check each, so it does not tell whether the account exists.

> [!NOTE]
> The equal cost needs `hashing.*.verify` on (Laravel's default) and a default cache store that keeps its values between requests. A right password renews a hash of an older cost unless `hashing.rehash_on_login` is `false`; until then a wrong password for that account takes the time of its own cost.

---

<a name="registration"></a>
## Registration

Creates a new user account and returns an authenticated response with a Sanctum token.

**Endpoint:** `POST {prefix}/auth/register`

**Middleware:** `throttle:magic-starter-auth-register`

**Rate Limit:** 3 requests per minute, keyed by IP.

### Request Body

```json
{
  "name": "John Doe",
  "email": "user@example.com",
  "password": "Secret123",
  "password_confirmation": "Secret123",
  "locale": "en",
  "timezone": "Europe/Istanbul",
  "subscribe_newsletter": true,
  "invitation": "kP9mQ2xT7vLc4WnB8dRfJ3sHyA6uZeG1"
}
```

| Field                   | Type    | Rules                                                                                     |
|-------------------------|---------|-------------------------------------------------------------------------------------------|
| `name`                  | string  | Required, or optional with `registration.requires_name` off (see [Registering Without a Name](#registering-without-a-name)). Max 255 characters. |
| `email`                 | string  | Required (or `required_without:phone` in dual mode). Valid email. Unique in users table.   |
| `phone`                 | string  | Required (or `required_without:email` in dual mode). E.164 format. Unique in users table.  |
| `password`              | string  | Required. Min 8 chars, must contain letters, numbers, and mixed case. Must be confirmed.   |
| `password_confirmation` | string  | Required. Must match `password`.                                                          |
| `locale`                | string  | Optional. Must be in `config('magic-starter.supported_locales')`.                          |
| `timezone`              | string  | Optional. Must be a valid IANA timezone identifier.                                        |
| `subscribe_newsletter`  | boolean | Optional. When `true` and the newsletter feature is enabled, creates a subscriber record.  |
| `invitation`            | string  | Optional, only read with the `teams` feature. The token of a team invitation. Max 255 characters. |

An application accepts fields of its own here with `MagicStarter::useRegisterRules()`: see [Fields of Your Own](profile.md#fields-of-your-own).

> [!NOTE]
> The `locale` and `timezone` fields are auto-detected from request headers (`Accept-Language`, timezone headers) when not explicitly provided. They fall back to the defaults in `config('magic-starter.defaults')`.

### Success Response (201)

```json
{
  "data": {
    "user": { "..." },
    "token": "1|abc123..."
  },
  "message": "Registration successful"
}
```

The user resource shape is the same as described in [Login](#login).

> [!NOTE]
> When the `email-verification` feature is enabled and the user has an email address, a verification notification is automatically sent upon registration, except for an address proved by an invitation (below).

<a name="registering-without-a-name"></a>
### Registering Without a Name

Set `registration.requires_name` to `false` (`MAGIC_STARTER_REGISTRATION_REQUIRES_NAME=false`) and a request that leaves `name` out registers the account. It is named as a [one-time code sign-up](#otp-account-creation) names one: the part of the email before the `@`, or `User` for an account with only a phone. A `name` that is sent is still validated and may not be empty.

`GET {prefix}/settings` reports the setting as `features.registration_requires_name`, so the client knows whether to ask for a name.

> [!NOTE]
> The naming happens in the default `CreateUser` action. A `CreatesUsers` implementation of your own receives an input without the `name` key.

### Registering With an Invitation

With the `teams` feature on, `invitation` answers a team invitation while registering. When the token names an unexpired invitation sent to the registering email (compared ignoring case), the account is created with a verified address (no verification mail), joins the invited team, and has that team as its current one. The `201` answer then gains a top-level `joined_team`:

```json
{
  "data": {
    "user": { "..." },
    "token": "1|abc123..."
  },
  "message": "Registration successful",
  "joined_team": {
    "id": "9d3c5e2a-7b1f-4c8e-a2d6-0f4b8e1c7a35",
    "name": "Acme"
  }
}
```

Any other token (unknown, expired or sent to another address) registers as if it were absent, with no `joined_team` and the usual verification mail. When the join itself is refused (a member cap, say), the account is still created and verified and the response has no `joined_team`. The request never sets the verified timestamp: only a matching invitation does. See [Registering With an Invitation](teams.md#registering-with-an-invitation).

### Validation Error Response (422)

```json
{
  "message": "The email has already been taken.",
  "errors": {
    "email": ["The email has already been taken."]
  }
}
```

---

<a name="pending-sign-up"></a>
## Pending Sign-Up

With the `pending-sign-up` feature on (off by default), a registration with an email address opens no session until the address is proven. It answers the same for a free address and for one that already has an account: the difference reaches only the mailbox, which gets a link for a free address and a notice for a used one.

These keep the `201` answer above: a registration with a phone number and no email, and one whose [invitation](#registering-with-an-invitation) token matches the address. Guest sign-in, one-time codes, providers and device codes sign in as before.

`POST {prefix}/auth/register` takes the request body above and answers `202`:

```json
{
  "data": {
    "handle": "4mQ0...64 characters",
    "email": "jane@example.com",
    "expires_at": "2026-01-16T09:00:00.000000Z"
  },
  "message": "Check your email to finish signing up."
}
```

The `handle` is the client's secret for this sign-up: keep it as you would keep a token, and send it in a request body, never in a URL.

<a name="pending-sign-up-endpoints"></a>
### Endpoints

| Endpoint | Body | Answer |
|:---------|:-----|:-------|
| `POST auth/pending-sign-up/resend` | `handle` | `202`, as the registration. A new link is mailed and the earlier one stops working. |
| `PUT auth/pending-sign-up` | `handle`, `email` | `202`, as the registration, for the new address. A used address is accepted and gets the notice. |
| `POST auth/pending-sign-up/session` | `handle` | The "I have verified" call: `200` with `data.user` and `data.token` (or the [two-factor challenge](#two-factor-challenge)) once, after the mailed link was opened. |

`expires_at` is set by the registration; a resend or a change of address does not move it.

| Status | `code` | When | What the client does |
|:-------|:-------|:-----|:---------------------|
| `409` | `pending_sign_up_unverified` | The address is not proven yet (`session` only) | Keep waiting, offer resend and change of address. |
| `422` | `pending_sign_up_invalid` | The handle is unknown, expired, already swapped, or ended by a reset, a code or a link opened beside another sign-up (`errors.handle`) | Drop the handle and show sign-in. |
| `422` | `pending_sign_up_link_invalid` | The link is replaced, lost to another proof of the address, or names nothing | Show sign-in or registration. |
| `403` | | The link's signature is wrong or expired | Same as above. |
| `422` | | Validation failed (`errors`) | Show the field errors. |
| `429` | | A [limit](#pending-sign-up-setup) | Wait for `Retry-After`. |

<a name="pending-sign-up-proof"></a>
### Proving the Address

The mailed link is `{frontend_url}/auth/verify-sign-up?id=&hash=&expires=&signature=`. The client's page calls `GET {prefix}/auth/pending-sign-up/verify/{id}/{hash}?expires=&signature=`; without a `frontend_url` the mail links that route itself.

- The first opening creates the account with a verified address, through `CreatesUsers`, and answers `200` with `data.user` and `data.token`. With `phone-otp` on, the account starts without the phone number of the registration, so ask for it after the sign-in.
- A later opening answers `200` with `"data": null`.
- The device that registered then swaps its handle for a session of its own, once. It gets `422` if the account's password was changed since.

Two other proofs of the mailbox complete a waiting sign-up:

- **A password reset.** `POST auth/forgot-password` mails a reset link for an address that has only a pending sign-up, and `reset-password/check` and `reset-password` answer it as they answer any reset. The account gets the chosen password.
- **A one-time code.** `POST auth/otp/verify` with the email creates the account and signs it in. The account has no password; one is set with `POST user/password/set`.

After either of the two every handle waiting for the address is ended, and the account gets the name and your own fields of the sign-up, not its phone number or newsletter consent: whoever proved the address may not be who registered. The reset mail of a pending sign-up is sent at most once per the broker's `throttle` and `mails_per_address_per_day` times a day.

Until it is proven, a password sign-in answers the `401` of a wrong password. Several sign-ups may wait for one address; the first one proven wins. A link opened while another one waits creates the account and opens its session as usual, but without the password and the phone number of the registration, and every waiting handle ends: the device that registered then signs in with a code or a password reset. An account made for the address by any other way (a code, a provider, an invitation) wins over all of them.

With the feature on, two more things change:

- `POST auth/forgot-password` sends its mail after the response, so every address is answered alike.
- A [provider sign-in](social-login.md) whose provider has not verified the email is refused with `409 social_email_unverified`, whether or not an account holds the address, unless the identity is already linked. A provider that verifies no address cannot create accounts.

<a name="pending-sign-up-setup"></a>
### Limits and Setup

```bash
php artisan magic-starter:install --features=pending-sign-up
php artisan migrate
```

- The mails are queued, so run a queue worker.
- The application's scheduler runs `magic-starter:pending-sign-ups:prune` hourly, which removes expired sign-ups.
- The installer publishes `create_pending_sign_ups_table` and `make_password_nullable_on_users_table`. An application that switches the feature on by hand publishes both.
- A custom `CreatesUsers` receives a random `password` nobody knows, and `email_verified_at`; the account then gets the password hash the registration stored. Fields added with [`MagicStarter::useRegisterRules`](profile.md#fields-of-your-own) are stored until the proof and arrive in the same input. An uploaded file cannot be one of them.
- A phone number another account took while the sign-up waited is left off the new account.

| Config key | Default | What it bounds |
|:-----------|:--------|:---------------|
| `pending_sign_up.expires_minutes` | `1440` | How long a sign-up waits. |
| `pending_sign_up.requests_per_hour_per_ip` | `30` | Registrations, resends and changes of address an hour from one network address. |
| `pending_sign_up.mails_per_address_per_day` | `10` | Those that may name one receiving address in a day. |

The registration keeps its own limit of 3 a minute per IP. `GET settings` carries `features.pending_sign_up`.

---

<a name="logout"></a>
## Logout

Revokes the current Sanctum access token. An account's other devices stay signed in.

A guest's sign-out ends the guest session for good: every token the guest holds is revoked and its `device_id` is released, as a [claim](#guest-authentication) does. A later `POST auth/guest` from the same device opens a NEW guest row (201), and no token the guest held can claim it. The row keeps `is_guest`, so a job pruning abandoned guests can still reclaim it.

**Endpoint:** `POST {prefix}/auth/logout`

**Middleware:** `auth:sanctum`

### Request Body

No body required. The token is identified from the `Authorization` header.

### Success Response (200)

```json
{
  "data": null,
  "message": "Logged out successfully"
}
```

---

<a name="current-user"></a>
## Current User

Returns the currently authenticated user.

**Endpoint:** `GET {prefix}/auth/user`

**Middleware:** `auth:sanctum`

### Success Response (200)

```json
{
  "data": {
    "id": "9a8b7c6d-...",
    "name": "John Doe",
    "email": "user@example.com",
    "phone": null,
    "is_guest": false,
    "email_verified_at": "2025-01-01T00:00:00.000000Z",
    "locale": "en",
    "timezone": "UTC",
    "profile_photo_url": null,
    "two_factor_enabled": false,
    "current_team": { "..." },
    "all_teams": [ "..." ],
    "created_at": "2025-01-01T00:00:00.000000Z",
    "updated_at": "2025-01-01T00:00:00.000000Z"
  }
}
```

With the `suspensions` feature on, a suspended account also gets `suspension`, an object with `reason`, `message`, `until` and `appeal_url`. The key is missing otherwise. See [Account Suspension](../guides/account-suspension.md#the-answer).

---

<a name="social-login"></a>
## Social Login

Google, Apple, GitHub and Microsoft sign-in, plus connecting and disconnecting providers from the profile, is documented in [Social Login](social-login.md). It is available when `Features::socialLogin()` is on, and it needs `HasSocialAccounts` and `NormalizesEmail` on the user model.

---

<a name="password-reset"></a>
## Password Reset

A two-step flow: first request a reset link, then submit the new password with the token received via email. In between, the client can check that the token is still good.

### Send Reset Link

Sends a password reset email. Always returns 200 regardless of whether the email exists, to prevent user enumeration.

**Endpoint:** `POST {prefix}/auth/forgot-password`

**Middleware:** `throttle:magic-starter-auth-password-reset`

**Rate Limit:** 3 requests per minute, keyed by IP + email.

#### Request Body

```json
{
  "email": "user@example.com"
}
```

| Field   | Type   | Rules              |
|---------|--------|--------------------|
| `email` | string | Required. Email.   |

#### Success Response (200)

```json
{
  "data": null,
  "message": "If an account with that email exists, a password reset link has been sent."
}
```

> [!NOTE]
> The reset link points to your frontend application: `MagicStarterServiceProvider::boot()` builds `{frontend}/auth/reset-password?token=...&email=...`, where `{frontend}` is `config('magic-starter.frontend_url')`, falling back to `config('app.frontend_url')` and then the application's own root. Set `MAGIC_STARTER_FRONTEND_URL`.

### Check the Reset Token

Tells whether the token from the email is still good, so the client can say that a link has expired before it asks for a new password. The check does not consume the token.

**Endpoint:** `POST {prefix}/auth/reset-password/check`

**Middleware:** `throttle:magic-starter-auth-password-reset`

**Rate Limit:** 3 requests per minute, keyed by IP + email, and 30 per minute per IP. The request for a link, the check and the reset share both.

#### Request Body

```json
{
  "token": "a1b2c3d4...",
  "email": "user@example.com"
}
```

| Field   | Type   | Rules                                     |
|---------|--------|-------------------------------------------|
| `token` | string | Required. The reset token from the email. |
| `email` | string | Required. Email.                          |

#### Success Response (204)

No body. The token still resets the password afterwards.

#### Error Response (422)

One answer for a wrong, expired, used or replaced token and for an address without an account, so it does not tell whether the account exists. Each of them costs one hash check, which outweighs the few lookups they differ by.

```json
{
  "data": null,
  "message": "This password reset token is invalid."
}
```

> [!NOTE]
> The equal cost holds for the `database` and `cache` drivers of `auth.passwords`, and needs a default cache store that keeps its values between requests. A token repository of your own has to do one hash check for a missing or expired token itself, and must not spend the token in `exists()`: the reset below makes this check first.

### Reset Password

Resets the user's password using the token from the email.

A reset signs the account out everywhere: every API token is revoked, an approved [device code](device-code-sign-in.md) that was not exchanged yet is deleted, and every sign-in still under way ends. The person signs in again on each device with the new password. A password change by a signed-in user leaves the other sessions alone, unless [`pending-email`](profile.md#pending-email-change) is on: then it ends them. With the feature on, a reset also drops a pending email change. A reset of an account whose address was never proven (`email_verified_at` empty on a model that implements `MustVerifyEmail`) also removes every linked provider and, with `phone-otp` on, the phone number; the person adds them again from the profile. A guest that saved an email address becomes a registered account: `is_guest` is cleared, its `device_id` is released and `GuestConverted` is dispatched.

**Endpoint:** `POST {prefix}/auth/reset-password`

**Middleware:** `throttle:magic-starter-auth-password-reset`

**Rate Limit:** 3 requests per minute, keyed by IP + email.

#### Request Body

```json
{
  "token": "a1b2c3d4...",
  "email": "user@example.com",
  "password": "NewSecret123",
  "password_confirmation": "NewSecret123"
}
```

| Field                   | Type   | Rules                                                                           |
|-------------------------|--------|---------------------------------------------------------------------------------|
| `token`                 | string | Required. The reset token from the email.                                       |
| `email`                 | string | Required. Email.                                                                |
| `password`              | string | Required. Min 8 chars, letters, numbers, mixed case. Must be confirmed.         |
| `password_confirmation` | string | Required. Must match `password`.                                                |

#### Success Response (200)

```json
{
  "data": null,
  "message": "Your password has been reset."
}
```

#### Error Response (422)

Returned when the token is invalid, expired, or the email does not match.

```json
{
  "data": null,
  "message": "This password reset token is invalid."
}
```

---

<a name="guest-authentication"></a>
## Guest Authentication

Creates or retrieves a guest user identified by a device ID, and issues a Sanctum token. Guest users have `null` email and `null` password.

**Endpoint:** `POST {prefix}/auth/guest`

**Middleware:** `throttle:magic-starter-guest-auth`

**Rate Limit:** 10 requests per minute, keyed by IP + device ID, and 60 per minute per IP.

> [!NOTE]
> This endpoint is only available when the `guest-auth` feature is enabled in `config('magic-starter.features')`.

### Request Body

```json
{
  "device_id": "a1b2c3d4-e5f6-..."
}
```

| Field       | Type   | Rules                        |
|-------------|--------|------------------------------|
| `device_id` | string | Required. Max 255 characters. |

### Success Response (201 -- new guest, 200 -- returning guest)

```json
{
  "data": {
    "user": {
      "id": "...",
      "name": "Guest",
      "email": null,
      "phone": null,
      "is_guest": true,
      "..."
    },
    "token": "1|abc123..."
  },
  "message": "Guest session started"
}
```

When a returning guest authenticates (same `device_id`), all previous tokens are revoked before issuing a new one to prevent session buildup.

When the guest registers or is deleted while the request runs, the answer is `422` on `device_id` and no session changes. Send the request again: the `device_id` is free by then and opens a new guest.

A `device_id` only ever matches a row that is still a guest. An account that was promoted out of a guest session, a guest that was claimed by the endpoint below, or a guest that [signed out](#logout), releases the identifier, so a later call with that same `device_id` opens a NEW guest row (201) rather than returning the old one. Nothing reads `device_id` on a registered account, so releasing it costs that account nothing, and it is what stops an identifier that travels in a request body with no credential beside it from reopening somebody's promoted account.

### Claim a Guest Session

Moves a guest session into an account that already exists. This is the case conversion cannot serve: the person signs in to an account they already had, so the guest row and the account row are two different users and everything the guest accumulated is scoped to a user id nobody will authenticate as again.

The caller authenticates as the TARGET account and presents the guest session's own token in the body, so both halves are proved by possession.

**Endpoint:** `POST {prefix}/auth/guest/claim`

**Middleware:** `auth:sanctum`, `throttle:magic-starter-guest-auth`

**Rate Limit:** 10 requests per minute, keyed by IP + device ID (this payload carries none), and 60 per minute per IP.

> [!NOTE]
> This endpoint is only available when the `guest-auth` feature is enabled in `config('magic-starter.features')`.

#### Request Body

```json
{
  "guest_token": "3|xyz789..."
}
```

| Field         | Type   | Rules                                                     |
|---------------|--------|-----------------------------------------------------------|
| `guest_token` | string | Required. The guest session's own plain-text Sanctum token. |

#### Success Response (200)

```json
{
  "data": {
    "user": {
      "id": "...",
      "is_guest": false,
      "..."
    },
    "claimed": true
  }
}
```

`claimed` reports whether this call performed the transfer. A repeat of a claim that already succeeded answers 200 with `claimed: false`, because the first call deleted the guest's tokens and there is no live guest session left to claim. That keeps a client's retry safe without pretending a second transfer took place, and the same answer covers a token that has expired or aged past `sanctum.expiration`.

#### Refusal (422)

```json
{
  "message": "The selected guest token is invalid.",
  "errors": {
    "guest_token": ["The selected guest token is invalid."]
  }
}
```

One refusal for four causes, deliberately: the token names something that cannot be authenticated, something that is not the configured user model, a user that is not a guest, or the caller themselves. Telling them apart would turn the endpoint into an oracle about other people's tokens.

#### What Moves

The whole transfer runs in one database transaction.

1. The package moves the rows it owns. That is the guest's database notifications and support conversations, and nothing else (a conversation filed under a team the account does not belong to moves to the account's current team): notification settings carry a unique key per type and channel, so a guest's defaults would collide with choices the account has already made; a personal team is not moved because the target already owns one; newsletter subscriptions are keyed on an email address a guest never had.
2. `AnilcanCakir\MagicStarter\Events\GuestClaimed` is dispatched with both user models. This is the whole seam for your own data: reassign your tables from `$event->guest` to `$event->target` in a listener.
3. The guest's tokens are deleted and its `device_id` is released. The row keeps `is_guest`, so a job pruning abandoned guests can still reclaim it; with no token, no device ID, no email and no password, nothing can authenticate as it again.

> [!WARNING]
> The event is dispatched SYNCHRONOUSLY, inside that transaction, and a queued listener is not supported. A listener that implements `ShouldQueue` would run after the commit, so its failure could no longer roll the claim back. Keep the listener synchronous and let it throw: a throw unwinds the whole claim and leaves the guest exactly as it was.

```php
use AnilcanCakir\MagicStarter\Events\GuestClaimed;
use Illuminate\Support\Facades\Event;

Event::listen(GuestClaimed::class, function (GuestClaimed $event): void {
    Bookmark::query()
        ->where('user_id', $event->guest->getAuthIdentifier())
        ->update(['user_id' => $event->target->getAuthIdentifier()]);
});
```

---

<a name="one-time-codes"></a>
## One-Time Codes

A two-step sign-in without a password: send a 6-digit code to a phone number or an email address, then verify the code to receive an auth token. A code lives 5 minutes, works once, and is dead after 10 wrong guesses, of which one IP gets 5. A new code replaces the previous one and starts with fresh guesses.

> [!NOTE]
> The endpoints exist when `phone-otp` or `email-otp` is in `config('magic-starter.features')`. `phone` is accepted only with `phone-otp` on, `email` only with `email-otp` on.

### Send OTP

Sends a 6-digit code to the recipient. The answer is the same whether or not an account holds the phone or the email. A phone code goes through the `SendsOtpCodes` contract, which you must bind in your application; an email code goes through `SendsEmailOtpCodes`, whose default queues a mail in the request's language, so a queue worker has to run.

**Endpoint:** `POST {prefix}/auth/otp/send`

**Middleware:** `throttle:magic-starter-otp`

**Rate Limit:** 30 codes per 15 minutes from one IP, at most 3 of them to one recipient, and at most 10 a day to one recipient. Whatever the IP, one recipient gets one code per 30 seconds, 5 per 15 minutes and 20 a day, counted for 24 hours from the first. Past those 20 it still gets one an hour, asked for by an IP that sent it none that day. The `otp` config block holds the numbers. A refusal is a `429` with `Retry-After` in seconds, the same whether or not an account holds the recipient. For the day limit it can be many hours, so a client offers another way to sign in rather than a countdown.

An IP a right code for the recipient was entered from keeps its 10 a day for 30 days, whatever the recipient was sent from elsewhere. The cache holds the latest five such IPs of a recipient, hashed. The 30 seconds and the 5 per 15 minutes apply to it as well. These limits do not cover the owner on a new IP while the recipient's day is used up: they have only the one code an hour, shared with every other new IP. Offer a password or a provider sign-in beside the code.

A request with the bearer of an account whose [`identity_code_channel`](#otp-confirm-identity) is `email`, to that email, is counted apart from every other send to it: the numbers per recipient are then the account's, and the half an IP gets is one session's. The 30 per IP still hold. A phone stays under the recipient's limits, because the package records no proof of a number. The first five codes a day the sender throws on cost none of it.

#### Request Body

```json
{
  "email": "jane@example.com"
}
```

| Field   | Type   | Rules                           |
|---------|--------|---------------------------------|
| `phone` | string | E.164 format. Exactly one of `phone` and `email` is required; both together answer `422`. |
| `email` | string | Valid email, at most 255 characters, lower-cased by the server. |

With `phone-otp` alone, `phone` is required and an `email` beside it is ignored.

#### Success Response (200)

```json
{
  "message": "OTP sent successfully",
  "expires_in": 300
}
```

`expires_in` is the seconds the code works, the same for every recipient. A client reads it instead of copying the number, for example to tell an expired code from a wrong one after a `401` from [Verify OTP](#verify-otp). It is the life of the code the package caches and is not read from a `VerifiesOtpCodes` of your own.

### Verify OTP

Verifies the code and signs in the user who holds the phone number or the email address. The verification logic is delegated to the `VerifiesOtpCodes` contract.

**Endpoint:** `POST {prefix}/auth/otp/verify`

**Middleware:** `throttle:magic-starter-otp`

**Rate Limit:** 30 requests per minute per IP, and `otp.max_guesses` (5) per IP for each code sent, counted on after the code is used. When no code went to the recipient in the last 5 minutes, that second limit counts per IP + recipient over 5 minutes. A refusal is a `429` with `Retry-After` in seconds.

#### Request Body

```json
{
  "email": "jane@example.com",
  "code": "123456",
  "name": "Jane Doe"
}
```

| Field   | Type   | Rules                              |
|---------|--------|------------------------------------|
| `phone` or `email` | string | The recipient the code was sent to, under the rules above. |
| `code`  | string | Required. Exactly 6 characters.    |
| `name`  | string | Optional, at most 255 characters. Read only when the code creates an account. |

#### Success Response (200)

Same shape as the [Login](#login) success response, also when the code created the account. An account with confirmed two-factor authentication gets the [two-factor challenge](#two-factor-challenge) answer instead of a token.

#### Error Response (401)

Returned for a wrong, expired, spent or dead code alike. After 10 wrong guesses only a new code helps; one IP gets a `429` after 5, until a new code is sent or the 5 minutes since its first guess are over (`Retry-After` holds the seconds left).

```json
{
  "message": "Invalid or expired OTP"
}
```

#### Error Response (404)

Returned when the code is right, nobody holds the recipient, and `otp.registration` is off.

```json
{
  "message": "User not found"
}
```

#### Error Response (409)

Returned when the code is right but the account holding the email must not be handed over by a code, see [Unverified Accounts](#otp-unverified-accounts).

```json
{
  "message": "An account holds this email address without having confirmed it. Sign in another way or reset your password.",
  "code": "email_unconfirmed"
}
```

<a name="otp-account-creation"></a>
### Account Creation

Set `otp.registration` (`MAGIC_STARTER_OTP_REGISTRATION=true`) and a right code for an unknown recipient creates the account instead of answering `404`. It follows a social sign-up:

- the account has no password, and an email code marks the address verified;
- the name is the sent `name`, else the part of the email before the `@`, else `User`;
- locale and timezone come from the `Accept-Language` and `X-Timezone` headers, then from `defaults`;
- `Registered` fires, and `Verified` for an email.

A guest session is not converted by the sign-in: post its token to [`auth/guest/claim`](#guest-authentication) afterwards, as after any other sign-in.

> [!NOTE]
> `users.password` must be nullable, and `users.email` too for an account created from a phone. `magic-starter:install --features=email-otp` publishes the migration for the password. An app that uncomments the feature by hand, and selected none of `social-login`, `phone-otp` and `guest-auth`, has to copy the package's `database/migrations/make_password_nullable_on_users_table.php` into its own migrations.

<a name="otp-unverified-accounts"></a>
### Unverified Accounts

An email code proves the mailbox, but the account on that address may have been registered by somebody else. When the user model implements `MustVerifyEmail` and the address was never verified, the sign-in claims the account the way a [social sign-in](social-login.md#claiming-an-unverified-account) does: the password is removed, the remember token rotated, the phone removed, every token, approved device code, provisional provider link and push device deleted, every sign-in still under way ended, and the address marked verified.

The rest of the row, and whatever was saved in your own tables, stays. Often the first registrant and the person with the code are the same: they signed up with a password and never verified the address. The package cannot tell, so set the rows aside rather than delete them, or require a verified address before sensitive data is saved. `AnilcanCakir\MagicStarter\Events\UnverifiedAccountClaimed` is the point to set them aside: it is dispatched synchronously inside the claim's transaction, before the address is marked verified, with `$event->via` set to `otp`.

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

A listener that throws rolls the claim back and the sign-in answers 500. The code is spent by then, so the person asks for a new one. What rolls back, how to change the user in the listener, and why a password reset does not dispatch the event are described under [Data the first registrant saved](social-login.md#claimed-account-data).

An account with confirmed two-factor is not claimed and meets the challenge. The sign-in is refused with `409 email_unconfirmed` when a provider already proved another owner for the account, when a guest account holds the address, and when the code went to a lookalike of the stored address, which a MySQL collation calls equal (`gmàil.com` and `gmail.com`). A user model that does not implement `MustVerifyEmail` cannot be claimed: its account signs in by an email code only while `email_verified_at` is set. With `email-otp` on, changing the address through `PUT user/profile` clears that column, with or without `email-verification`. With [`pending-email`](profile.md#pending-email-change) on, the address changes only once it is proven, and is then marked verified. A phone has no verified state, so a phone code signs in the account as it is.

<a name="otp-confirm-identity"></a>
### Confirming Identity with a Code

An account a code created has no password, so it confirms a [sensitive action](social-login.md#step-up-confirmation) such as deleting itself with another code.

1. The user resource names the address in `identity_code_channel`: `email`, `phone` or `null`. The phone is named only once your application binds its own `SendsOtpCodes`: the default sender writes to the log, so nobody would get the code.
2. The client sends that address of the signed-in user to `POST {prefix}/auth/otp/send`, with the user's bearer: codes to the verified email then have [limits of their own](#send-otp), whatever else was sent to it.
3. `POST {prefix}/user/confirm-identity` with `{"code": "123456"}` answers `{"data": {"confirmation_token": "c0nf1rm..."}}`.
4. The sensitive endpoint takes that `confirmation_token`, once, within `social.confirmation_ttl` seconds.

**Middleware:** `auth:sanctum`, `throttle:magic-starter-confirm-identity` (`otp.max_guesses` in 5 minutes per account)

The code is checked against the account's own address, never one from the request. A wrong code answers `422` on `code`, not `401`, because the caller stays signed in. The channel is `null`, and every code is refused, for an account with a password, a guest, an account with confirmed two-factor (it sends a TOTP code) and an account whose only address is an unverified email. The email comes before the phone when both would do. The route exists while `email-otp` or `phone-otp` is on.

> [!WARNING]
> `PUT {prefix}/user/profile` changes the phone without a proof, and the email too unless [`pending-email`](profile.md#pending-email-change) is on. A code sent to the account's phone, or to its verified email, confirms a sensitive action. If that is too weak for your app, require a proof in your own `UpdatesUserProfiles` action.

---

<a name="two-factor-challenge"></a>
## Two-Factor Challenge

Completes a two-factor authentication challenge after a successful login that returned `"two_factor": true`. Accepts either a TOTP code from an authenticator app or a recovery code.

**Endpoint:** `POST {prefix}/auth/two-factor-challenge`

**Middleware:** `throttle:magic-starter-2fa-challenge`

**Rate Limit:** 5 requests per minute and 20 per hour for one account, whatever the IP, and 30 per minute per IP. A refusal is a `429` with `Retry-After` in seconds.

> [!NOTE]
> This endpoint is only available when the `two-factor-authentication` feature is enabled in `config('magic-starter.features')`.

### Request Body (TOTP code)

```json
{
  "two_factor_token": "eyJpdiI6...",
  "code": "123456"
}
```

### Request Body (Recovery code)

```json
{
  "two_factor_token": "eyJpdiI6...",
  "recovery_code": "abcde-12345"
}
```

| Field              | Type   | Rules                                    |
|--------------------|--------|------------------------------------------|
| `two_factor_token` | string | Required. The encrypted challenge token from the login response. |
| `code`             | string | Nullable. The 6-digit TOTP code.         |
| `recovery_code`    | string | Nullable. A one-time recovery code.      |

When `recovery_code` is provided, the `code` field is automatically nullified. Provide one or the other, not both.

The challenge token expires after the configured TTL (`config('magic-starter.two_factor.challenge_token_ttl')`, default: 5 minutes).

The challenge token also carries the `remember_me` the login sent, so the token this endpoint issues gets the same lifetime the login would have given it. A challenge token minted before this field existed counts as `remember_me: false`.

### Success Response (200)

Same shape as the [Login](#login) success response.

### Error Responses (422)

**Expired token:**

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "two_factor_token": ["Two-factor authentication token has expired."]
  }
}
```

**Invalid TOTP code:**

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "code": ["The provided two-factor authentication code was invalid."]
  }
}
```

**Invalid recovery code:**

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "recovery_code": ["The provided two-factor authentication recovery code was invalid."]
  }
}
```

---

<a name="switch-team"></a>
## Switch Team

Switches the authenticated user's current team. The user must be a member of the target team.

**Endpoint:** `PUT {prefix}/user/current-team`

**Middleware:** `auth:sanctum`

> [!NOTE]
> This endpoint is only available when the `teams` feature is enabled in `config('magic-starter.features')`.

### Request Body

```json
{
  "team_id": "9a8b7c6d-..."
}
```

| Field     | Type   | Rules                                         |
|-----------|--------|-----------------------------------------------|
| `team_id` | string | Required. UUID. Must exist in the teams table. |

Authorization is enforced via the `switchTo` Gate -- the user must be permitted to switch to the given team.

### Success Response (200)

```json
{
  "data": {
    "id": "...",
    "name": "John Doe",
    "email": "user@example.com",
    "current_team": {
      "id": "9a8b7c6d-...",
      "name": "My Team",
      "..."
    },
    "..."
  },
  "message": "Team switched successfully"
}
```

### Error Response (403)

```json
{
  "message": "You are not a member of this team."
}
```

<a name="gotchas"></a>
## Gotchas

| Mistake | Fix |
|:--------|:----|
| Treating a `200` from login as signed in | When the answer carries `"two_factor": true` it holds a `two_factor_token`, not a Sanctum token. Post it to the two-factor challenge. |
| Letting the reset link open the backend host | Set `MAGIC_STARTER_FRONTEND_URL`; the link is built from `frontend_url`. |
| Sending the guest token as the bearer on `auth/guest/claim` | Authenticate as the target account and put the guest session's token in the body. |
| Queueing a listener for `GuestClaimed` or `UnverifiedAccountClaimed` | The event runs inside the claim's transaction. Keep the listener synchronous and let it throw to undo the claim. |
| Expecting `auth.phone` or `auth.email` to switch on OTP | They only name the identifiers of the password login and registration. One-time codes need the `phone-otp` or `email-otp` feature. |
| Binding `SendsOtpCodes` to deliver email codes | It only ever receives phone numbers. Bind `SendsEmailOtpCodes` to replace the package's mail. |
| Retrying login in a loop | The limiter allows 5 attempts a minute per IP and email, then answers `429`. |
| Reading a session out of a registration with `pending-sign-up` on | It answers `202` with `data.handle`; the session comes from the link or from `pending-sign-up/session`. |

<a name="related-documentation"></a>
## Related Documentation

- [Two-Factor Authentication](./two-factor-authentication.md): enrolling and the challenge in detail.
- [Social Login](./social-login.md): Google, Apple, GitHub and Microsoft sign-in.
- [Sign-in Handoff](./sign-in-handoff.md): carrying a signed-in session into a browser.
- [Configuration](../getting-started/configuration.md): `auth.*`, `frontend_url` and token lifetimes.
