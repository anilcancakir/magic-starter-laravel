# Profile Management

The JSON endpoints a signed-in user manages their own profile with: details, password, email change, photo, account deletion, email verification, sessions, the newsletter and the analytics opt-out, plus the public settings API.

- [Quick Reference](#quick-reference)
- [Update Profile](#update-profile)
- [Update Password](#update-password)
- [Pending Email Change](#pending-email-change)
  - [Limits](#pending-email-limits)
- [Delete Account](#delete-account)
- [Profile Photo](#profile-photo)
- [HasProfilePhoto Trait](#has-profile-photo-trait)
- [Email Verification](#email-verification)
  - [Who Has to Verify](#requires-email-verification)
  - [Refusing on the Server](#refusing-on-the-server)
  - [Verifying Can Sign Out](#verifying-can-sign-out)
- [Settings API](#settings-api)
- [Newsletter Subscription](#newsletter)
  - [Consent Record](#newsletter-consent)
  - [Confirmation Mail](#newsletter-confirmation)
  - [One-Click Unsubscribe](#newsletter-unsubscribe)
  - [Marketing Audience](#newsletter-audience)
  - [Email Changes and Deletion](#newsletter-email-changes)
- [Analytics Preference](#analytics-preference)
- [Session Management](#session-management)
- [Extended Profile](#extended-profile)
- [Publishing Your Own Columns](#publishing-your-own-columns)
- [Fields of Your Own](#fields-of-your-own)
- [Gotchas](#gotchas)
- [Related Documentation](#related-documentation)

<a name="quick-reference"></a>
## Quick Reference

All endpoints are JSON-only (no views or redirects) and sit under the configured route prefix. Every one needs `auth:sanctum` unless the table says otherwise.

| Method and URI | Needs | Does |
|:---------------|:------|:-----|
| `PUT user/profile` | | Updates the profile fields. |
| `PUT user/password` | | Changes the password. |
| `POST user/pending-email/confirm` | `pending-email` and `email-otp` | Confirms a new address with the mailed code. |
| `POST` or `DELETE user` | | Schedules the account for deletion. |
| `POST user/profile-photo`, `DELETE user/profile-photo` | `profile-photos` | Uploads or removes the photo. |
| `GET email/verify/{id}/{hash}` | `email-verification` or `pending-email`, no auth | Verifies the address through a signed link. |
| `POST email/verification-notification` | `email-verification` | Sends a new verification link. |
| `GET settings` | no auth | The public settings the client reads before sign-in. |
| `GET user/newsletter`, `PUT user/newsletter` | `newsletter-subscription` | Reads or changes the subscription. |
| `GET user/analytics`, `PUT user/analytics` | `analytics-preference` | Reads or changes the analytics opt-out. |
| `GET sessions`, `DELETE sessions/{token}`, `DELETE sessions/other` | `sessions` | Lists and revokes sessions. |

<a name="update-profile"></a>
## Update Profile

Updates the authenticated user's profile information.

| Property | Value |
|----------|-------|
| **Method** | `PUT` |
| **URI** | `user/profile` |
| **Auth** | `auth:sanctum` |
| **Middleware** | `throttle:magic-starter-contact-change`, and `throttle:magic-starter-identity-check` with `pending-email` on |
| **Controller** | `ProfileController@update` |
| **Request** | `UpdateProfileRequest` |
| **Response** | `UserResource` |

### Fields

| Field | Type | Rules |
|-------|------|-------|
| `name` | string | Optional, but never empty when sent; min:2, max:255 |
| `email` | string | Nullable, valid email, max:255, unique per user table |
| `phone` | string | Nullable, max:20, E.164 format (requires `extended-profile` feature). With `phone-otp` or `auth.phone` on, 422 when another account holds a number that is new to this one |
| `timezone` | string | Nullable, valid IANA timezone (requires `extended-profile` or `timezones` feature) |
| `locale` | string | Nullable, must be in `magic-starter.supported_locales` (requires `extended-profile` feature) |

Guest users may additionally pass `password` and `password_confirmation` to upgrade their account in a single call. The password must be at least 8 characters with letters, numbers, and mixed case. When a guest provides an email/phone and a password, they are automatically converted to a full user (`is_guest` becomes `false`). The conversion dispatches `AnilcanCakir\MagicStarter\Events\GuestConverted` once, after the transaction commits, from this endpoint or from a guest setting a first password; listen to it for anything a host does for a new registered account, such as a welcome message.

When the email changes and the `email-verification` feature is enabled, `email_verified_at` is reset to `null` and a new verification notification is sent. With `email-otp` on and `email-verification` off it is reset too, without the notification: a sign-in by code proves the new address. [`social-link-confirmation`](social-login.md#link-confirmation) resets it the same way, because a mailed link is offered for a verified account alone.

With the `pending-email` feature on, a new email needs a proof of the account, waits until it is confirmed, and is no longer refused as already taken. More rate limits apply too: see [Pending Email Change](#pending-email-change).

A field that is not sent keeps its value, so one field can be updated alone.

**Rate Limit:** `profile.contact_changes_per_hour` (5) requests an hour per account that name another email address or phone number, whatever the session, and one that is refused with a `422` counts too. Saving anything else is not limited, and neither is sending the address and the number the account already has. A refusal is a `429` with `Retry-After` in seconds, and nothing of the request is saved.

### Request Example

```http
PUT /user/profile
Authorization: Bearer {token}
Content-Type: application/json

{
    "name": "Jane Doe",
    "email": "jane@example.com",
    "phone": "+15551234567",
    "timezone": "America/New_York",
    "locale": "en"
}
```

### Response Example

```json
{
    "data": {
        "id": 1,
        "name": "Jane Doe",
        "email": "jane@example.com",
        "phone": "+15551234567",
        "is_guest": false,
        "email_verified_at": "2025-01-15T10:30:00.000000Z",
        "requires_email_verification": false,
        "locale": "en",
        "timezone": "America/New_York",
        "profile_photo_url": null,
        "two_factor_enabled": false,
        "has_password": true,
        "identity_code_channel": null,
        "created_at": "2025-01-10T08:00:00.000000Z",
        "updated_at": "2025-01-15T10:30:00.000000Z"
    }
}
```

---

<a name="update-password"></a>
## Update Password

Updates the authenticated user's password.

| Property | Value |
|----------|-------|
| **Method** | `PUT` |
| **URI** | `user/password` |
| **Auth** | `auth:sanctum` |
| **Controller** | `ProfileController@updatePassword` |
| **Request** | `UpdatePasswordRequest` |

### Fields

| Field | Type | Rules |
|-------|------|-------|
| `current_password` | string | Required (optional for guest users without a password) |
| `password` | string | Required, min:8, letters + numbers + mixed case, confirmed |
| `password_confirmation` | string | Required |

The `current_password` is verified against the stored hash via `Hash::check()`. Guest users who have no password set yet can skip the `current_password` field. An account with no password at all (a social-only one) answers 422 `password_not_set`; it sets its first password through [Set a Password](social-login.md#set-a-password).

With the `pending-email` feature on, a password change also ends the account's other sessions: see [Pending Email Change](#pending-email-change). The response is the same.

### Request Example

```http
PUT /user/password
Authorization: Bearer {token}
Content-Type: application/json

{
    "current_password": "OldP@ssw0rd",
    "password": "NewP@ssw0rd",
    "password_confirmation": "NewP@ssw0rd"
}
```

### Response Example

```json
{
    "data": null,
    "message": "Password updated successfully."
}
```

---

<a name="pending-email-change"></a>
## Pending Email Change

With the `pending-email` feature on, a new email address replaces the old one only after it is proven, and a password change ends the account's other sessions.

```bash
php artisan magic-starter:install --features=pending-email
php artisan migrate
```

Besides that:

- The installer publishes `add_pending_email_to_users_table`. An application that switches the feature on by hand publishes that migration itself.
- Add `pending_email_secret` to `$hidden` on your user model.
- Run `php artisan route:cache` again where routes are cached.
- Run a queue worker: the mails are queued.
- A published `config/magic-starter.php` that lacks one of the keys under [Limits](#pending-email-limits) gets the default.
- Turn it on together with a `magic_starter` client that sends the proof. An older client gets a `422` when it changes the address.

### Asking for a Change

`PUT user/profile` with an `email` other than the account's needs a proof:

| Account | Sends | When wrong or missing |
|:--------|:------|:----------------------|
| With a password | `password` | `422` on `password` |
| Without a password | `code` (authenticator) or `confirmation_token`, as for [`DELETE user`](#delete-account) | `422` `step_up_required` with `accepts` |
| Guest without a password | Nothing | Not refused |

A request that does not change the address reads no proof. `email: null` on an account that has an address needs the proof too, takes effect at once and drops a pending change.

```json
{
    "email": "jane.new@example.com",
    "password": "CurrentP@ssw0rd"
}
```

The answer is `200` with the user. `email` and `email_verified_at` are unchanged, and the other fields of the request (`name`, for one) are saved at once. `pending_email` is the new address and `pending_email_expires_at` is when its code or link stops working. Both keys are in the payload only with the feature on, and are `null` when nothing is pending or the change expired.

```json
{
    "data": {
        "id": 1,
        "email": "jane@example.com",
        "email_verified_at": "2025-01-15T10:30:00.000000Z",
        "pending_email": "jane.new@example.com",
        "pending_email_expires_at": "2025-01-16T09:15:00.000000Z"
    }
}
```

The answer is the same whether or not an account holds the new address. A free address is mailed a 6-digit code that works for 15 minutes with `email-otp` on, or a link that works for 60 minutes with it off. An address in use is mailed a notice that it already belongs to an account.

To resend, send the same request again with the proof. A second change replaces the first, and the earlier code or link stops working. There is no cancel route: an unconfirmed change expires by itself.

### Confirming with a Code

With `email-otp` on as well, the signed-in user posts the code:

| Property | Value |
|:---------|:------|
| **Method** | `POST` |
| **URI** | `user/pending-email/confirm` |
| **Auth** | `auth:sanctum` |
| **Middleware** | `throttle:magic-starter-pending-email` |
| **Route Name** | `magic-starter.user.pending-email.confirm` |

```json
{
    "code": "123456"
}
```

The answer is `200` with the user: `email` is the new address, `email_verified_at` is now and `pending_email` is `null`. Every refusal is the same `422`, for a wrong, expired, replaced or used-up code and for an address that another account has:

```json
{
    "message": "...",
    "code": "pending_email_code_invalid",
    "errors": {
        "code": ["..."]
    }
}
```

A code takes `otp.max_guesses` guesses. The route allows 10 requests a minute and 30 an hour per session, and 60 an hour per account. A [suspended account](../guides/account-suspension.md) is refused here, as on `PUT user/profile`.

### Confirming with a Link

With `email-otp` off, the mail carries the [verification link](#email-verification) clients already open: `{frontend}/auth/verify-email?id=&hash=&expires=&signature=`, replayed as `GET email/verify/{id}/{hash}?expires=&signature=`. It answers `200` `Email verified successfully.` once the address is swapped, also when opened twice. A link that was replaced, whose address another account has by now, or whose account is [suspended](../guides/account-suspension.md) answers `403` `Invalid verification link.`; an expired one answers `403` `Invalid signature.`. The route is registered when `email-verification` or `pending-email` is on.

### After the Swap

By code or by link, the swap fires `Illuminate\Auth\Events\Verified`, promotes a guest that has a password, and drops the provider links that were never confirmed, so [Verifying Can Sign Out](#verifying-can-sign-out) applies.

### Password Changes

`PUT user/password` ends every other session of the account:

- Their tokens are deleted through `RevokesApiTokens`, one call per token, with their push devices.
- Approved device codes not yet exchanged are deleted.
- Sign-ins still waiting (a two-factor challenge, a handoff code, a social one-time code) stop working.
- A pending email change is dropped.

The token that made the request keeps working. A guest's first password does none of this. A password reset and a [claim of an unverified account](social-login.md#claiming-an-unverified-account) drop a pending change too.

<a name="pending-email-limits"></a>
### Limits

These apply to requests that change the email or the phone, and refused requests count:

| Key | Default | Counted |
|:----|:--------|:--------|
| `profile.contact_changes_per_hour` | `5` | Per account in an hour, and half of it, rounded up, per session |
| `profile.contact_changes_per_hour_per_ip` | `30` | Per network address in an hour |
| `profile.email_changes_per_address_per_day` | `10` | Per receiving address in a day, over all accounts |

A change of address also counts against `magic-starter-identity-check`. A refusal is a `429` with `Retry-After`.

### Clients and Your Own Code

`GET settings` always carries `features.pending_email`. With `features.email_otp` it tells the client whether to ask for a code or to say that a link was mailed.

- Your own `UpdatesUserProfiles` has to start the pending change itself, or extend the default action. The request checks the proof before the action runs; the action does not.
- `ConfirmsPendingEmails` (default `Actions\ConfirmPendingEmail`) confirms the code and the link.
- Your own `UpdatesUserPasswords` ends the sessions itself.
- Staff change an address at once in the [admin panel](admin-panel.md)'s user form, which drops a pending change of that account and resets the verification as it does without the feature. `Support\PendingEmail::isRequired()` is `false` during that save, so your own action can ask it. A staff tool of your own wraps its call of the contract in `PendingEmail::withoutProof(fn () => ...)`.

---

<a name="delete-account"></a>
## Delete Account

Schedules the authenticated user's account for deletion. Nothing is deleted in the request: every token is revoked now and the account is purged after the grace period, and signing in again before then cancels it. With `immediately: true` the purge is queued at once instead. See [Account Deletion](account-deletion.md) for the pipeline.

| Property | Value |
|----------|-------|
| **Method** | `POST` or `DELETE` |
| **URI** | `user/` |
| **Auth** | `auth:sanctum` |
| **Controller** | `ProfileController@destroy` |
| **Request** | `DeleteAccountRequest` |
| **Response** | `202 Accepted` |

### Fields

| Field | Type | Rules |
|-------|------|-------|
| `password` | string | Required for a user with a password |
| `code` | string | A current TOTP code, for a password-less user with confirmed 2FA |
| `confirmation_token` | string | A step-up token from the social confirm flow or a [one-time code](authentication.md#otp-confirm-identity), for a password-less user |
| `immediately` | boolean | Optional. `true` queues the purge now instead of after the grace period; 422 when [`allow_immediate`](account-deletion.md#refusing-immediate-deletion) is off |

A user with a password confirms with it. A guest without a password needs no proof. Any other password-less user sends `code` or `confirmation_token`, or the request answers 422 `step_up_required`.

### Request Example

```http
DELETE /user/
Authorization: Bearer {token}
Content-Type: application/json

{
    "password": "CurrentP@ssw0rd"
}
```

### Response

`202 Accepted` with `data.deletion_scheduled_at` and a `message`. With `immediately: true` the body also carries `data.immediate: true` and the `deletion_immediate` message; without it the body is exactly the scheduled one. The refusals and the step-up are the same either way, and nothing is queued when one of them answers. An owned team that another member belongs to, or that holds a live subscription, answers 422 with `code` `owns_shared_teams` or `team_has_active_subscription` and the `team_ids` to resolve first; with `account_deletion.hand_on_shared_teams` on, a shared team is no longer a reason to refuse, and the purge [hands it on](account-deletion.md#handing-on-shared-teams). A live subscription billing the user directly answers 422 `subscription_active` with an empty `team_ids`, unless `account_deletion.billing` is `release`: then the request is accepted, the Stripe subscription is cancelled with no proration, and `data.billing` lists what was `cancelled` and which store subscriptions (`store`) the user still has to cancel in the store. See [Releasing Billing](account-deletion.md#releasing-billing).

---

<a name="profile-photo"></a>
## Profile Photo

Available when the `profile-photos` feature is enabled in `config/magic-starter.php`.

### Upload Profile Photo

| Property | Value |
|----------|-------|
| **Method** | `POST` |
| **URI** | `user/profile-photo` |
| **Auth** | `auth:sanctum` |
| **Controller** | `ProfilePhotoController@update` |
| **Request** | `UpdateProfilePhotoRequest` |
| **Response** | `UserResource` |

| Field | Type | Rules |
|-------|------|-------|
| `photo` | file | Required, image, max:1024 KB (1 MB) |

The photo is stored on the disk configured by `magic-starter.profile_photo_disk` (falls back to `filesystems.default`, typically `public`) with no visibility or ACL call, so it is as public as that disk's own `visibility` setting: set `'visibility' => 'public'` on an S3 disk that serves its objects by ACL, or serve the bucket by policy. The storage path is controlled by `magic-starter.profile_photo_path` (default: `profile-photos`). A previous photo is deleted from the disk once the new one is stored.

The file is not kept as sent. It is turned upright, scaled down to 2048 pixels on its longest edge and re-encoded, which drops its metadata (the place it was taken included). JPEG, PNG and WebP keep their type, and any other image becomes a PNG of its first frame. A file that does not decode (an animated WebP among them), or one of more than 20 million pixels, answers `422` on `photo`. An account sends at most 10 photos a minute, team photos included; after that the answer is `429`.

#### Request Example

```http
POST /user/profile-photo
Authorization: Bearer {token}
Content-Type: multipart/form-data

photo: (binary image file)
```

#### Response Example

```json
{
    "data": {
        "id": 1,
        "name": "Jane Doe",
        "profile_photo_url": "https://your-app.com/storage/profile-photos/abc123.jpg",
        "..."
    }
}
```

### Delete Profile Photo

| Property | Value |
|----------|-------|
| **Method** | `DELETE` |
| **URI** | `user/profile-photo` |
| **Auth** | `auth:sanctum` |
| **Controller** | `ProfilePhotoController@delete` |
| **Response** | `UserResource` |

Removes the photo file from disk and sets `profile_photo_path` to `null`. The `profile_photo_url` in the response is `null` again (see [HasProfilePhoto Trait](#has-profile-photo-trait)).

#### Request Example

```http
DELETE /user/profile-photo
Authorization: Bearer {token}
```

---

<a name="has-profile-photo-trait"></a>
## HasProfilePhoto Trait

The `HasProfilePhoto` trait (`AnilcanCakir\MagicStarter\Traits\HasProfilePhoto`) provides the `profile_photo_url` accessor used by `UserResource`.

### profilePhotoUrl Accessor

`getProfilePhotoUrlAttribute(): ?string`

If `profile_photo_path` is set, returns the public URL from the configured filesystem disk (`magic-starter.profile_photo_disk`). If the disk driver supports the `url()` method, it generates the full URL; otherwise it returns the raw path.

When no photo is stored it returns `null`, and the client draws its own initials. A generated image would cost a third-party round trip per avatar, send the person's name to that third party, fail offline, arrive in colours the client's design system did not choose, and be impossible to tell apart from a real upload.

### Configuration

| Config Key | Default | Description |
|------------|---------|-------------|
| `magic-starter.profile_photo_disk` | `filesystems.default` | Filesystem disk for photo storage |
| `magic-starter.profile_photo_path` | `profile-photos` | Storage directory within the disk |

---

<a name="email-verification"></a>
## Email Verification

Available when the `email-verification` feature is enabled.

### Verify Email Address

| Property | Value |
|----------|-------|
| **Method** | `GET` |
| **URI** | `email/verify/{id}/{hash}` |
| **Middleware** | `signed:relative` (no auth required) |
| **Route Name** | `verification.verify` |
| **Controller** | `EmailVerificationController@verify` |

This is a public endpoint protected by a signed URL (not `auth:sanctum`). The `{hash}` parameter is a SHA-1 of the user's email address. The link is validated to ensure it matches the user's current email, preventing reuse after an email change. With `pending-email` on, the same route also confirms a [pending email change](#pending-email-change).

The mailed link depends on `magic-starter.frontend_url`. Without it, the mail carries this signed route and the API answers it with the JSON below. With it, the mail opens the client's verify page, `{frontend}/auth/verify-email?id=&hash=&expires=&signature=`, and that page replays the four values as `GET email/verify/{id}/{hash}?expires=&signature=` against the API. The signature is relative: it covers the path and expiry, not the host, because the mail goes out from whichever host the request came in on (a staff resend comes from the panel host) and the client calls the API host. `magic_starter` 0.0.53 and later ships that page.

| Status | Response |
|--------|----------|
| Success | `200` `{"message": "Email verified successfully."}` |
| Already verified | `200` `{"message": "Email already verified."}` |
| Invalid hash | `403` `{"message": "Invalid verification link."}` |
| User not found | `404` |
| Invalid signature | `403` (Laravel signed middleware) |

### Send Verification Notification

| Property | Value |
|----------|-------|
| **Method** | `POST` |
| **URI** | `email/verification-notification` |
| **Auth** | `auth:sanctum` |
| **Middleware** | `throttle:magic-starter-email-verification` |
| **Route Name** | `verification.send` |
| **Controller** | `EmailVerificationController@sendVerificationNotification` |

Sends a signed verification link to the authenticated user's email address.

| Status | Response |
|--------|----------|
| Sent | `202` `{"message": "Verification link sent."}` |
| Already verified | `200` `{"message": "Email already verified."}` |
| No email address | `400` `{"message": "No email address to verify."}` |

#### Request Example

```http
POST /email/verification-notification
Authorization: Bearer {token}
```

<a name="requires-email-verification"></a>
### Who Has to Verify

Every user payload carries `requires_email_verification`, a boolean a client can hold an account on. It is `true` only when all of these are so:

- the `email-verification` feature is on and the user model uses the package's `MustVerifyEmail` trait,
- the account is not a guest and has an email address,
- `email_verified_at` is empty.

A client reads a missing field as `false`, because an older server does not send it.

A sign-up through a provider that vouched for the address sets `email_verified_at`. The link alone does not count: after a change of address it says nothing about the new one, so such an account answers `true`, as a password account does.

A sign-in with a mailed code sets `email_verified_at`, so it proves the address. The exception is an account with a confirmed second factor: it signs in through the challenge and the mailed code is not recorded, so with an unproven address it answers `true` until the verification link is opened.

A sign-in with a code sent to a phone is not recorded, and a phone number can be typed into the profile, so a phone never counts: an account that signed in by phone and added an address afterwards answers `true`. An application that records the proof itself overrides the method.

`requiresEmailVerification()` on the user model decides it, so override it there:

```php
// In the class body, with the package's trait imported at the top of the file.
use MustVerifyEmail {
    requiresEmailVerification as starterRequiresEmailVerification;
}

public function requiresEmailVerification(): bool
{
    return $this->phone_verified_at === null && $this->starterRequiresEmailVerification();
}
```

Accounts created before you turned `email-verification` on, and never verified since, answer `true` as well. A client that starts to read the field holds them from that day. To let them in, hold only newer ones:

```php
public function requiresEmailVerification(): bool
{
    return $this->created_at?->isAfter('2027-01-01') && $this->starterRequiresEmailVerification();
}
```

<a name="refusing-on-the-server"></a>
### Refusing on the Server

To refuse such an account on the server too, put the middleware on your own routes. The package puts it only on [setting up a second factor](two-factor-authentication.md#enable-2fa):

```php
use AnilcanCakir\MagicStarter\Http\Middleware\RequireVerifiedEmail;

Route::middleware(['auth:sanctum', RequireVerifiedEmail::class])->group(function () {
    // ...
});
```

It answers `403` with `{"message": "...", "code": "email_unverified"}`, and it runs after the authentication wherever a group lists it. Laravel's own `verified` middleware sends no `code` with its 403. It also reads `hasVerifiedEmail()` and not `requiresEmailVerification()`, so it refuses accounts the field lets in: one without an address, and an unproven one while the feature is off.

> [!WARNING]
> Never put it into `magic-starter.route_middleware`. That list wraps every package route, so a held account could no longer prove its address, correct it, sign out or delete itself.

When you gate a group of your own that also holds the package's actions, leave these routes outside it:

| Route | Why a held account needs it |
|:------|:----------------------------|
| `GET auth/user` | The client asks whether the address is proven by now. |
| `POST auth/logout` | Leaving. |
| `PUT user/profile` | Correcting a mistyped address. |
| `POST user/pending-email/confirm` | Proving the corrected address by code, with `pending-email` on. |
| `POST email/verification-notification`, `GET email/verify/{id}/{hash}` | Sending and opening the link. |
| `DELETE user` and `POST user` | Deleting the account; both do the same. |
| `POST user/confirm-identity` | Confirms a deletion on an account without a password. |

<a name="verifying-can-sign-out"></a>
### Verifying Can Sign Out

Opening the verification link deletes every provider link that was never confirmed, and with one of them every token of the account (see [Provisional links](./social-login.md#provisional-links)). A Microsoft sign-up is always such an account, because Microsoft does not vouch for the address. So a client has to expect a `401` right after the address was verified, from the same request that asks whether it is. The provider button no longer opens that account either: offer a password reset, or a sign-in with a mailed code where `email-otp` is on.

---

<a name="settings-api"></a>
## Settings API

A public, unauthenticated endpoint that exposes feature flags and locale/timezone defaults for client bootstrapping.

| Property | Value |
|----------|-------|
| **Method** | `GET` |
| **URI** | `settings` |
| **Middleware** | `throttle:magic-starter-settings` |
| **Controller** | `SettingsController@index` |

This endpoint intentionally does not require authentication. It only exposes allowlisted values and never leaks internal configuration (URLs, token TTLs, model classes, file paths).

### Response Example

```json
{
    "supported_locales": ["en", "tr", "de"],
    "features": {
        "registration": true,
        "registration_requires_name": true,
        "teams": true,
        "social_login": false,
        "email_verification": true,
        "guest_auth": false,
        "phone_otp": false,
        "email_otp": false,
        "pending_email": false,
        "otp_registration": false,
        "newsletter": true,
        "extended_profile": true,
        "two_factor_authentication": true,
        "sessions": true,
        "profile_photos": true,
        "notifications": true,
        "timezones": true,
        "releases": false,
        "announcements": false,
        "immediate_account_deletion": true
    },
    "auth": {
        "email": true,
        "phone": false
    },
    "defaults": {
        "locale": "en",
        "timezone": "UTC"
    }
}
```

With the `remote-switches` feature on, the body also carries `switches`, a list of `{key, message}` for the [remote switches](../guides/remote-switches.md#what-the-client-reads) that are off for the caller, and the response is sent with `Cache-Control: no-store, private`.

---

<a name="newsletter"></a>
## Newsletter Subscription

Available when the `newsletter-subscription` feature is enabled.

### Show Subscription Status

| Property | Value |
|----------|-------|
| **Method** | `GET` |
| **URI** | `user/newsletter` |
| **Auth** | `auth:sanctum` |
| **Controller** | `NewsletterController@show` |

Returns the status of the user's own subscription. The subscription belongs to the user, not to an address, so it keeps working after the user changes their email.

#### Response Example (subscribed)

```json
{
    "subscribed": true,
    "source": "profile",
    "subscribed_at": "2025-03-10T14:00:00.000000Z"
}
```

#### Response Example (not subscribed)

```json
{
    "subscribed": false
}
```

### Update Subscription

| Property | Value |
|----------|-------|
| **Method** | `PUT` |
| **URI** | `user/newsletter` |
| **Auth** | `auth:sanctum` |
| **Controller** | `NewsletterController@update` |

| Field | Type | Rules |
|-------|------|-------|
| `subscribe` | boolean | Required |

Subscribing records the user's [consent](#newsletter-consent) with `source` set to `profile` and sends the [confirmation mail](#newsletter-confirmation). Unsubscribing withdraws the consent without deleting the record. Requires the user to have an email address; returns `400` otherwise. The response shape is the same as `GET user/newsletter`, and `subscribed_at` is the time of the latest consent.

#### Request Example

```http
PUT /user/newsletter
Authorization: Bearer {token}
Content-Type: application/json

{
    "subscribe": true
}
```

#### Response Example

```json
{
    "subscribed": true,
    "source": "profile",
    "subscribed_at": "2025-03-10T14:00:00.000000Z"
}
```

#### Error: No Email

```json
// 400
{
    "message": "Email address required for newsletter subscription."
}
```

### <a name="newsletter-consent"></a>Consent Record

One `newsletter_subscribers` row per user (`user_id` is unique and the row goes with the user). Besides `email` (a copy kept in step with the user's), `is_active` and `source`, the row carries the consent behind it:

| Column | Meaning |
|--------|---------|
| `consented_at` | When the user last gave consent |
| `consent_version` | `magic-starter.newsletter.consent_version`, the version of your consent wording at that moment |
| `consent_source` | Where the consent was given: `profile` or `registration` (the `subscribe_newsletter` flag of `POST auth/register`) |
| `unsubscribed_at` | When the consent was withdrawn, `null` while it stands |
| `unsubscribe_token` | The secret of the [unsubscribe link](#newsletter-unsubscribe), minted once and never rotated; hidden from serialization |

Raise `consent_version` (`MAGIC_STARTER_NEWSLETTER_CONSENT_VERSION`) whenever the wording users agreed to changes, so each row says which text it rests on. Rows written before this record existed read `consent_version` `pre-e5a`, with `consented_at` set to their creation time.

Subscribing again after a withdrawal reactivates the same row: the token stays, `unsubscribed_at` is cleared, and `consented_at`, `consent_version` and `consent_source` are rewritten with the new consent. Subscribing while already subscribed changes nothing but the consent record, and sends no second mail.

### <a name="newsletter-confirmation"></a>Confirmation Mail

Each time a user goes from not subscribed to subscribed, `NewsletterSubscribedNotification` is queued to their address, in their locale. It states the date of the consent and carries the unsubscribe link. It is a notice, not a double opt-in: the subscription is already active when it is sent. The queue worker has to be running, and a transport failure fails the queued job, not the request that recorded the consent. The mail copy lives in `lang/{en,tr}/newsletter.php` under `magic-starter::newsletter.mail`.

### <a name="newsletter-unsubscribe"></a>One-Click Unsubscribe

Every newsletter mail can carry the same link, built from the row's token:

| Method | URI | What it does |
|--------|-----|--------------|
| `GET` | `/newsletter/unsubscribe/{token}` | Shows a confirmation page, or says it is already done. Changes nothing |
| `POST` | `/newsletter/unsubscribe/{token}` | Withdraws the consent and answers `200` with the result page |

The two routes are `magic-starter.newsletter.unsubscribe` and `magic-starter.newsletter.unsubscribe.store`. They are registered with the feature on, outside `magic-starter.route_prefix` and outside every middleware group, because the URL is baked into mail that was already sent. The token is the only credential: there is no session, cookie or CSRF token, and an unknown token answers `404` with a page that names nothing.

`GET` is deliberately read-only, since mail scanners and link previews follow every link. The `POST` is the one a mail provider sends for RFC 8058 one-click unsubscribe, so a newsletter mail should carry both headers:

```
List-Unsubscribe: <https://api.example.com/newsletter/unsubscribe/{token}>
List-Unsubscribe-Post: List-Unsubscribe=One-Click
```

The `POST` accepts any body (`List-Unsubscribe=One-Click` included), is idempotent, and is throttled per token by `magic-starter-newsletter-unsubscribe` (10 per minute); the page is throttled per IP by `magic-starter-newsletter-unsubscribe-page` (60 per minute). The page renders in the owner's locale and sends `Referrer-Policy: no-referrer`.

### <a name="newsletter-audience"></a>Marketing Audience

`NewsletterSubscriber::marketable()` is the only audience a sender may use. It selects rows that are active, have a `consented_at`, have no `unsubscribed_at` and belong to a user:

```php
use AnilcanCakir\MagicStarter\Models\NewsletterSubscriber;

NewsletterSubscriber::query()->marketable()->each(function (NewsletterSubscriber $subscriber): void {
    // send, with $subscriber->unsubscribe_token in the footer link
});
```

The package sends no campaigns itself.

### <a name="newsletter-email-changes"></a>Email Changes and Deletion

The subscription follows its user. When a user's email changes through the profile action, any `$user->update()` or the admin panel's user form, the row's address is rewritten to match. Deleting the account deletes the row with its audit rows, see [Account Deletion](account-deletion.md).

A row written by address alone, as the previous release did, is claimed by the user whose address matches the first time that user reads or changes their subscription, and keeps working while old and new code run side by side during a deploy.

---

<a name="analytics-preference"></a>
## Analytics Preference

Available when the `analytics-preference` feature is enabled. It stores one boolean on the user's own row, `users.analytics_opt_out`, so the choice follows the account across devices. The package only records the choice: the client decides what to stop sending.

| Method and URI | Controller |
|:---------------|:-----------|
| `GET user/analytics` | `AnalyticsPreferenceController@show` |
| `PUT user/analytics` | `AnalyticsPreferenceController@update` |

Both answer `200` with the same shape, and `401` without a session:

```json
{
    "opted_out": false
}
```

`PUT` takes a required boolean `opted_out` and answers `422` for a missing or non-boolean value. A `null` column reads as `false`.

The `add_analytics_opt_out_to_users_table` migration adds the column with a default of `false`. It checks for the column first, so an application that already has `analytics_opt_out` on `users` keeps its own definition and data. The update writes the column with `forceFill()`, so the host's `User` model does not have to list it in `$fillable`.

---

<a name="session-management"></a>
## Session Management

Available when the `sessions` feature is enabled. Sessions are Sanctum personal access tokens.

### List Sessions

| Property | Value |
|----------|-------|
| **Method** | `GET` |
| **URI** | `sessions` |
| **Auth** | `auth:sanctum` |
| **Controller** | `SessionController@index` |
| **Response** | `SessionResource` collection |

Returns all active tokens for the authenticated user.

`agent` is parsed from the stored user agent by `SessionAgent`. **`browser`,
`platform` and `app` are EMPTY strings when it cannot name them**, never a word:
this is a package, and a literal here would be English frozen into every
consumer's UI. They are independent, so a partially readable agent reports the
half it read. Show your own translated label when all of them are empty.

`app` names a NATIVE client and is empty for a browser. `magic`'s network
provider sends `<App Name> (Flutter; <platform>)` by default, and this reads it:
`platform` comes back `iOS`, `browser` stays empty because a native client is not
a browser, and `is_mobile` is decided by the platform token rather than by a
substring sweep. Render `platform` with whichever of `browser` and `app` is
present; they are mutually exclusive by construction.

Before this, a native agent matched none of the browser patterns and none of the
platform patterns, so both came back empty, `is_mobile` came back false, and
`is_desktop` therefore came back TRUE: a phone's own session rendered as a
browser session on an unknown desktop.

#### Response Example

```json
{
    "data": [
        {
            "id": 42,
            "ip_address": "192.168.1.10",
            "user_agent": "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)...",
            "agent": {
                "browser": "Chrome",
                "platform": "Mac",
                "app": "",
                "is_desktop": true,
                "is_mobile": false
            },
            "location": {
                "city": "Istanbul",
                "country": "TR"
            },
            "is_current_device": true,
            "last_used_at": "2025-03-25T09:00:00.000000Z",
            "created_at": "2025-03-20T08:00:00.000000Z"
        },
        {
            "id": 38,
            "ip_address": "10.0.0.5",
            "user_agent": "Acme (Flutter; iOS)",
            "agent": {
                "browser": "",
                "platform": "iOS",
                "app": "Acme",
                "is_desktop": false,
                "is_mobile": true
            },
            "location": null,
            "is_current_device": false,
            "last_used_at": "2025-03-18T15:00:00.000000Z",
            "created_at": "2025-03-15T12:00:00.000000Z"
        }
    ]
}
```

### Revoke a Specific Session

| Property | Value |
|----------|-------|
| **Method** | `DELETE` |
| **URI** | `sessions/{token}` |
| **Auth** | `auth:sanctum` |
| **Controller** | `SessionController@destroy` |
| **Request** | `ConfirmPasswordRequest` |

Requires password confirmation. The `{token}` parameter is the token ID. Returns `404` if the token does not belong to the authenticated user. The device that session registered for [push](./notifications.md#where-a-push-goes) is removed with it.

#### Request Example

```http
DELETE /sessions/38
Authorization: Bearer {token}
Content-Type: application/json

{
    "password": "CurrentP@ssw0rd"
}
```

#### Response Example

```json
{
    "data": null,
    "message": "Session revoked successfully."
}
```

### Revoke All Other Sessions

| Property | Value |
|----------|-------|
| **Method** | `DELETE` |
| **URI** | `sessions/other` |
| **Auth** | `auth:sanctum` |
| **Controller** | `SessionController@destroyOther` |
| **Request** | `DestroyOtherSessionsRequest` (extends `ConfirmPasswordRequest`) |

Deletes all tokens except the one making the request, and the push devices registered with them. Requires password confirmation. Guest users without a password may skip the password field.

#### Request Example

```http
DELETE /sessions/other
Authorization: Bearer {token}
Content-Type: application/json

{
    "password": "CurrentP@ssw0rd"
}
```

#### Response Example

```json
{
    "data": null,
    "message": "Other sessions revoked successfully."
}
```

---

<a name="extended-profile"></a>
## Extended Profile

When the `extended-profile` feature is enabled in `config/magic-starter.php`, the profile update endpoint (`PUT user/profile`) accepts additional fields:

| Field | Type | Description |
|-------|------|-------------|
| `phone` | string | Phone number in E.164 format (e.g., `+15551234567`), max 20 chars |
| `locale` | string | Must be one of the values in `magic-starter.supported_locales` |
| `timezone` | string | Valid IANA timezone identifier (e.g., `America/New_York`) |

The `timezone` field is also available when only the `timezones` feature is enabled (without `extended-profile`), as determined by `Features::hasTimezoneOrExtendedProfileFeatures()`.

These fields are validated and stored by the `UpdateUserProfile` action. The `UserResource` always includes `locale`, `timezone`, and `phone` in its response regardless of the feature flag -- the feature flag only controls whether the update endpoint accepts these fields.

### Configuration

Enable the feature in `config/magic-starter.php`:

```php
'features' => [
    Features::extendedProfile(),
    // ...
],

'supported_locales' => ['en', 'tr', 'de'],
```

<a name="publishing-your-own-columns"></a>
## Publishing Your Own Columns

`UserResource` is not resolved through the container, so an application that adds a column to `users` cannot swap the resource to expose it. Register the extra fields instead, from `AppServiceProvider::boot()`:

```php
use AnilcanCakir\MagicStarter\MagicStarter;

MagicStarter::serializeUserUsing(fn ($user, $request) => [
    'subscription_tier' => $user->subscription_tier,
]);
```

The callback receives the user being serialised and the current request, and its return value is **merged over** the package's fields. Merging rather than replacing is what keeps your payload current: a field this package adds in a later release reaches you with no change on your side.

A key of yours that collides with one of the package's wins, so a value you own is yours to correct. The callback must return an array; anything else is refused by name rather than fataling inside the resource.

`MagicStarter::reset()` clears it, which matters in a test suite.

<a name="fields-of-your-own"></a>
## Fields of Your Own

To accept a field of your own at registration or on a profile save, register its rules from a service provider's `boot()`. You do not have to replace the request.

```php
use AnilcanCakir\MagicStarter\MagicStarter;
use Illuminate\Http\Request;

MagicStarter::useRegisterRules(fn (Request $request): array => [
    'company' => ['required', 'string', 'max:120'],
]);

MagicStarter::useProfileRules(fn (Request $request): array => [
    'company' => ['sometimes', 'required', 'string', 'max:120'],
]);
```

The validated fields reach your `CreatesUsers` and `UpdatesUserProfiles` actions in their input. The default actions ignore them, so bind a subclass to store them:

```php
use AnilcanCakir\MagicStarter\Actions\CreateUser;
use Illuminate\Contracts\Auth\Authenticatable;

class CreateCompanyUser extends CreateUser
{
    public function create(array $input): Authenticatable
    {
        $user = parent::create($input);
        $user->forceFill(['company' => $input['company']])->save();

        return $user;
    }
}
```

A field the package reads (`name`, `email`, `phone`, `password`, `locale`, `timezone` and the rest, whether or not its feature is on) cannot be redefined: such a rule, or one with a `*` in its first segment, fails the request with a `LogicException`.

<a name="gotchas"></a>
## Gotchas

| Mistake | Fix |
|:--------|:----|
| Expecting `DELETE user` to remove the account at once | It schedules the purge and revokes every token. Send `immediately: true` to queue the purge now. |
| Subscribing an account that has no email to the newsletter | The endpoint answers `400`. Collect an email first. |
| Sending extended profile fields with the feature off | `UserResource` always carries `locale`, `timezone` and `phone`, but the update endpoint accepts them only when the feature is on. |
| Adding a column to `users` and expecting `UserResource` to publish it | Register it with `MagicStarter::serializeUserUsing()`; its array is merged over the package fields. |
| Rendering a generated image for `profile_photo_url: null` | `null` means no photo is stored. The client draws its own initials. |
| Expecting `email` to change in the answer with `pending-email` on | The new address is in `pending_email` until it is confirmed. |
| Turning `pending-email` on without a queue worker | The code and the link go out by queued mail, so without a worker they are never sent. |

<a name="related-documentation"></a>
## Related Documentation

- [Account Deletion](./account-deletion.md): the grace period, the purge and the refusals.
- [Authentication](./authentication.md): the user payload every sign-in returns.
- [Notifications](./notifications.md): the preference matrix and mail branding.
- [Configuration](../getting-started/configuration.md): photo disks, `defaults.*` and the feature flags.
- [Models](../architecture/models.md): the `HasProfilePhoto` and `NewsletterSubscriber` internals.
