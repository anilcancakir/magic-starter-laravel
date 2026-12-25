# Profile Management

## Where to Find It

- `UpdateUserProfile`: name, email, phone, timezone and locale updates; guest conversion
- `UpdateUserPassword`: the password change, with a current-password check
- `ScheduleUserDeletion`, `DeleteUser`: the scheduled account deletion and the purge
- `HasProfilePhoto`: the `profile_photo_url` accessor
- `SessionAgent`: browser, platform and mobile detection from a user agent

## What to Watch For

### Profile updates and email changes

`UpdateUserProfile` compares the email with the locked row, not with the user it was given, and saves on that row; the user it was given ends up with the same values, `wasChanged()` included. Model events carry the locked instance. When the `email-verification` feature is on and the email changed, it force-fills `email_verified_at` to null and sends a new verification mail. `email-otp` alone clears it as well, without a mail, so nobody keeps a verified flag for an address they never proved. A replacement that writes `email_verified_at` does the same under `SignInStamp::guard()`. A guest may set a password in the same call; a registered user changes it through `PUT user/password`.

`PUT user/profile` takes `profile.contact_changes_per_hour` (5) requests an hour per account that name another email or phone, refused ones included; every other save is free (`magic-starter-contact-change`).

### Pending email change (`pending-email`)

- A new `email` needs a proof in the same request (`password`, or `code` or `confirmation_token` without a password; a guest without one needs none). The answer is 200 with `email` unchanged and `pending_email`, the same whether or not an account holds the address. `email: null` needs the proof too, takes effect at once and drops a pending change.
- With `email-otp` the client posts the mailed code to `POST user/pending-email/confirm` (refusals are one 422 `pending_email_code_invalid`); without it the mail carries the `email/verify/{id}/{hash}` link, a route then registered even without `email-verification`.
- `PUT user/password` ends every other session and every sign-in still under way, and drops a pending change; a guest's first password does none of this.
- The proof is checked by the request, not by `UpdateUserProfile`. A replacement of `UpdatesUserProfiles` starts the pending change itself while `PendingEmail::isRequired()` or extends the default, and one of `UpdatesUserPasswords` ends the sessions itself. The admin panel's user form changes an address at once and drops a pending change; a staff tool of your own wraps the call in `PendingEmail::withoutProof()`.
- Setup: `magic-starter:install --features=pending-email`, `migrate`, `pending_email_secret` in the user model's `$hidden`, a queue worker for the mails, and `route:cache` again. Limits: `profile.contact_changes_per_hour` (half per session), `contact_changes_per_hour_per_ip` and `email_changes_per_address_per_day`. See `doc/basics/profile.md`.

### Guest conversion

A guest becomes a registered account when it has an email or a phone and a password. `UpdateUserProfile`, `UpdateUserPassword` and `SetUserPassword` check this after they save and promote the user (`is_guest` false, `device_id` released) and dispatch `GuestConverted`. `UpdateUserPassword` skips the `current_password` check for a guest that has no password yet.

### Profile photos

`HasProfilePhoto` provides `profile_photo_url`: the disk URL when `profile_photo_path` is set, null otherwise, and the client draws its own initials. The disk is `magic-starter.profile_photo_disk` (default `public`), falling back to `filesystems.default` when that is null.

### Sessions and device detection

A session is a Sanctum token carrying `ip_address` and `user_agent`. With the `sessions` feature on, `GET sessions` lists them with `SessionAgent::parse()` results (browser, platform, mobile flag), `DELETE sessions/other` revokes every other token and `DELETE sessions/{token}` revokes one.

Both revocations and the account deletion below ask the caller to prove identity (`ConfirmsIdentity`): an account with a password sends `password`; a non-guest without a password sends a `confirmation_token` from a social re-authentication or a one-time code (`POST user/confirm-identity`), or a TOTP `code` when it has confirmed two-factor, and is refused with `step_up_required` otherwise; a guest without a password sends nothing.

### Password changes

A registered user sends `current_password`, `password` and `password_confirmation`. The action hashes the new password before saving, and `UpdateUserProfile` strips `password_confirmation` before it updates the row.

### Account deletion

`POST` or `DELETE user` calls `SchedulesUserDeletion` and answers 202: every token is revoked now and the account is purged after `magic-starter.account_deletion.grace_days` (default `30`); with `immediately` the purge is queued at once. With `magic-starter.account_deletion.allow_immediate` off (default `true`), `immediately: true` answers 422 on `immediately` before the identity proof is checked, a guest without a password excepted; the admin panel's schedule action is not affected, and `GET settings` reports the value as `features.immediate_account_deletion`. Signing in again during the grace period cancels a deletion the user asked for. `magic-starter:purge-deleted-users` deletes due accounts through `DeletesUsers`, which, in one transaction, refuses an account that owns a team other people belong to or that a subscription still bills, deletes the owned teams through `DeletesTeams`, detaches the other memberships, removes social accounts and notification data, deletes the tokens and then the user. Only after the commit does it revoke Apple sign-in, delete the OneSignal user and remove the photo and support files, since none of those can be rolled back.

What counts as billing the user (with `billing.billable` set to `user`) follows `magic-starter.account_deletion.billing`. Under `refuse`, the default, a store or a card subscription refuses the request with 422 `subscription_active` and holds the purge. Under `release` the request ends the card subscriptions in Stripe at once and is accepted; only a card subscription still valid at purge time holds it. A request refused before that cancels nothing; one refused with 401 because the account was claimed or reset during the Stripe call leaves what was cancelled cancelled. A store subscription does not refuse under `release`, because only the customer can cancel it: it is listed in the response's `data.billing.store` so the client can send the customer to the store, and it may keep billing after the account is gone. A caller that schedules an orphan (`orphan: true`) locks the user and checks the provider link still exists first.
