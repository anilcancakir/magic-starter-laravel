# Authentication

## Where to Find It

- `src/Actions/CreateUser.php`: registration, newsletter consent, the verification mail
- `src/Actions/CreateGuestUser.php`: guest sign-in keyed by `device_id`
- `src/Actions/CreateUserFromProvider.php`: social sign-up
- `src/Actions/LogOtpProvider.php`: the default OTP sender (it only logs; replace it in production)
- `src/Actions/SendEmailOtpCode.php`: the default email OTP sender (queues `EmailOtpNotification`)
- `src/Actions/CacheOtpVerifier.php`: the OTP verifier, single use with a guess limit
- `src/Actions/ResolveOtpUser.php`: who a verified code signs in as, and the account it creates
- `src/Http/Controllers/Concerns/AuthenticatesUsers.php`: token creation and the response shape
- `src/Http/Requests/LoginRequest.php`, `RegisterRequest.php`: rules that follow the identity strategy
- `src/Actions/IssueDeviceCode.php`, `ExchangeDeviceCode.php`, `ApproveDeviceCode.php`: the `device-code` sign-in (contracts `IssuesDeviceCodes`, `ExchangesDeviceCodes`, `ApprovesDeviceCodes`)
- `src/Http/Controllers/DeviceCodeController.php`, `DeviceApprovalController.php`, `src/Http/Requests/ApproveDeviceCodeRequest.php`: the device's and the approver's endpoints
- `src/Features.php`: `emailIdentity()`, `phoneIdentity()` and every feature check

## What to Watch For

### The identity strategy is config-driven (email, phone, or both)

- `Features::emailIdentity()` reads `magic-starter.auth.email` (default `true`); `Features::phoneIdentity()` reads `magic-starter.auth.phone` (default `false`).
- `LoginRequest` and `RegisterRequest` call both when they build their rules, so config, not code, decides what a request must carry.
- With both on, `email` is `required_without:phone` and `phone` is `required_without:email`: the user supplies at least one.
- A phone value always passes the `E164Phone` rule.
- `Features::registrationRequiresName()` reads `magic-starter.registration.requires_name` (default `true`, `features.registration_requires_name` in `GET settings`). Off, `POST auth/register` accepts a request without `name`, and `CreateUser` stores the email's local part, or `User` without an email, as a one-time code sign-up does; a sent `name` may not be empty. A custom `CreatesUsers` then gets an input without the `name` key.

### Guest users have a null email and a null password

- `CreateGuestUser` writes `email: null`, `password: null` and `is_guest: true`.
- It looks for a user that is still a guest with that `device_id` and returns it, so repeating the call does not create a duplicate. With no such guest it frees the `device_id` from any promoted account that still holds it and creates a new guest, because the device id is an anonymous key that must stop opening an account once it has credentials.
- A guest becomes a registered account through `UpdatesUserProfiles`, `UpdatesUserPasswords` or `SetsUserPasswords` once it has an email or a phone plus a password (see `profile.md`), not through `CreatesUsers`. Guard every email and password read with a null check.
- `POST auth/guest` answers 422 on `device_id` when the guest registered or was deleted while the request ran; the client sends it again and gets a new guest.
- `POST auth/guest/claim` (`ClaimsGuestAccounts`) moves a guest session's rows into an existing account the caller signs in to.

### A sign-up that waits (`pending-sign-up`)

- Off by default. `POST auth/register` with an email and no matching invitation answers 202 `{data: {handle, email, expires_at}}` for a free and a used address alike; no user row exists until the address is proven. Phone-only, invitation, guest, code, provider and device sign-ins keep their answers.
- With the handle: `POST auth/pending-sign-up/resend`, `PUT auth/pending-sign-up` (new `email`), `POST auth/pending-sign-up/session` (409 `pending_sign_up_unverified`, 422 `pending_sign_up_invalid`, or the session, once). The mailed link is `GET auth/pending-sign-up/verify/{id}/{hash}` (422 `pending_sign_up_link_invalid`).
- A password reset or a one-time code for the address completes the sign-up too, and ends its handle (`src/Actions/CompletePendingSignUp.php`, bound to `CompletesPendingSignUps`).
- A custom `CreatesUsers` gets a random `password` and `email_verified_at`; the stored hash is written after it returns.
- With the feature on, `forgot-password` mails after the response, and an unlinked provider identity with an unverified email is refused with `social_email_unverified`.
- Setup: `magic-starter:install --features=pending-sign-up`, `migrate`, a queue worker and the scheduler (`magic-starter:pending-sign-ups:prune`).

### A held address confirmed by mail (`social-link-confirmation`)

- Off by default, needs `social-login`. Only where the sign-in would answer `social_email_taken` for a provider-verified address that exactly one account holds and cannot be claimed, and that account proved the address (`email_verified_at` set, no guest; a profile email change clears it with the feature on): the answer is 409 `social_link_confirmation_required` with `data: {handle, email, expires_at, retry_after}` and the address is mailed a link. An account that already has an identity of that provider keeps `social_email_taken`.
- With the feature on, an unlinked identity with an unverified email is refused with `social_email_unverified`, account or not.
- Browser flow: the redirect is `?error=social_link_confirmation_required&code=...`; the client exchanges the code to get the same 409.
- `POST auth/social-link/session` `{handle}`: 409 `social_link_unconfirmed`, 422 `social_link_handle_invalid`, 403 `account_suspended`, or the session or two-factor challenge, once. `POST auth/social-link/resend` `{handle}`: 202, 429 `social_link_resend_too_soon` with `data.retry_after`, 422.
- The link is `GET|POST auth/social-link/confirm/{id}/{hash}` (signed). GET only shows a button; POST connects once through `ConnectsSocialAccounts` (422 `social_link_invalid`, 409 `social_account_taken`, 403 `account_suspended`). With a frontend URL the mail opens the client's `/auth/confirm-social-link?id&hash&expires&signature`, which must POST those to the API.
- A password change or reset and an email change end the open confirmations (`src/Support/SocialLinkConfirmations.php`, `src/Actions/ConfirmSocialLink.php`, bound to `ConfirmsSocialLinks`).
- Setup: `magic-starter:install --features=social-login,social-link-confirmation`, `migrate`, a queue worker and the scheduler (`magic-starter:social-links:prune`).

### A password reset signs every device out

- `POST auth/reset-password` replaces the password, rotates the remember token, deletes approved device codes and revokes every API token (`RevokesApiTokens`) in one transaction, then fires `PasswordReset` and deletes the provisional provider links. The client signs in again with the new password.
- `PUT user/password` by a signed-in user revokes nothing, unless `pending-email` is on: then it ends every other session and every sign-in still under way (see `profile.md`). With the feature on, a reset and a claim of an unverified account also drop a pending email change.

### A reset token can be checked before it is spent

- `POST auth/reset-password/check` takes `{token, email}` and answers 204 for a live token, which it does not consume, or one 422 for everything else, an unknown address included. It shares the `magic-starter-auth-password-reset` limiter (3 a minute per IP and email) with the link request and the reset, so check once when the reset screen opens, not on every keystroke.
- `POST auth/reset-password` runs the same check first and refuses with the same 422, so do not map the broker's status to a message of your own.
- `src/Support/ResetTokenCheck.php` keeps the refusals at one hash check each: the broker hashes only for an address with a live token, so every other path checks a cached stand-in hash. A custom token repository has to equalise its own work.

### A refused sign-in costs one hash check

- `POST auth/login` gives one 401 for an unknown identifier, a wrong password and an account without a password. `src/Support/HashCheck.php` checks the stand-in hash when nothing is stored; in a sign-in of your own, call `passes($password, (string) $user?->password)` before you look at whether the user exists.

### One verification mail per registration, guarded by object identity

- `MustVerifyEmail::sendEmailVerificationNotification()` sends at most once per model instance; a registration reaches it twice, once from `CreateUser` and once from the framework listener on `Registered`.
- The guard is an instance property, not a static keyed by id: a static would survive between requests under Octane and mute a customer's later resend.
- That is also its limit. Binding your own `CreatesUsers` and then firing `event(new Registered($user->fresh()))`, or reloading the model between the action and the event, hands the listener a different object and sends both mails again, with no warning. Pass the same instance through.
- `POST email/verification-notification` is unaffected: its own request, its own instance.
- With the `email-verification` feature off, the trait sends nothing.

### Holding an account until its address is proven

- The user resource sends `requires_email_verification`, decided by `requiresEmailVerification()` on the user model (`MustVerifyEmail` trait); override it there, not in the resource. True only with the feature on, a non-guest, an address and an empty `email_verified_at`. A provider link never counts by itself, a phone code leaves no mark, and a mailed code is not recorded on an account with a confirmed second factor.
- Accounts older than the feature that never verified are held too; an override on `created_at` lets them in.
- `RequireVerifiedEmail` answers 403 `email_unverified` on it. The package puts it only on enabling and confirming two-factor; add it to your own routes, never to `magic-starter.route_middleware`, which would close the routes that prove the address. Laravel's `verified` sends no `code` and does not ask the method.
- Verifying deletes provider links that were never confirmed (a Microsoft sign-up always has one) and then every token, so a client expects a 401 right after and offers a password reset or a mailed code.

### Social sign-up and a pre-verified email

- Social sign-up goes through `CreatesUsersFromProvider`, not `CreatesUsers`. It force-creates a passwordless user with `email_verified_at` set to now when the provider vouched for the address, fires `Registered`, and fires `Verified` in that case.
- What the app asks at sign-up and sends with a social sign-in (a referral code) is read from `UserRegisteredFromProvider` (`$user`, `$provider`, `$request`), dispatched at most once per created account with the request that signs the person in: the token request, or the exchange in the browser flow (nothing, then or later, if the code is never redeemed or the request fails after creating the account). Not for a linked or claimed account, a connect, a confirm or the loser of a race. The fields come from an unauthenticated client and the package neither validates nor stores them; a password sign-up gets them through `CreatesUsers`. `Event::listen(UserRegisteredFromProvider::class, function (UserRegisteredFromProvider $event): void { $validator = Validator::make(['referral_code' => $event->request->input('referral_code')], ['referral_code' => ['required', 'string', 'max:32', 'exists:referral_codes,code']]); if ($validator->fails()) { return; } $event->user->forceFill(['referred_by_code' => $validator->validated()['referral_code']])->save(); });`. Synchronous only (the request cannot be serialised). A throw is reported and the sign-in goes on; Laravel reports no `ValidationException`, `HttpException` or `ModelNotFoundException`, so use `fails()`, never `validate()`; a reported `QueryException` carries its bound values. Laravel 13's `FormRequest::failOnUnknownFields()` refuses the extra fields with a 422, and `user` is removed on the native Apple endpoint. A `CreatesUsersFromProvider` override needs nothing if it answers only with accounts it created; a `ResolvesSocialUsers` override delegates to `ResolveSocialUser` with the same `Request` and returns its user.
- `ResolveSocialUser` refuses an identity whose email an unlinked account holds (`social_email_taken`), except when the user model implements `MustVerifyEmail`, that account's address is unverified, it holds no confirmed link, it confirmed no second factor (checked only while `Features::twoFactorAuthentication()` is on) and the provider vouches for that exact email (a lookalike that the database collation calls equal is refused): then it claims the account (password removed, remember token rotated, phone removed under phone OTP, every issued token and approved device code revoked, provisional links and `push_devices` rows deleted, identity linked as confirmed, address verified). A pending handoff code, social one-time code or two-factor challenge carries `Support\SignInStamp` (a digest of the remember token), so rotating the token, as a claim and a password reset do, makes it answer as expired. A write of a credential or identifier, or a token mint, that starts from a user loaded earlier goes through `SignInStamp::guard($user, fn (Model $locked) => ...)`: it locks the user row first, compares the stamp and throws `AuthenticationException` (401) when the account was claimed or reset since. Lock the user before a device code, link or token everywhere, and never call the network inside the guard. OneSignal is not called by a claim: the old device unsubscribes when its next request answers 401, so keep private content out of push texts. A host override of `ResolvesSocialUsers` that keeps the old refusal leaves pre-registered addresses locked.
- A claim, here or by an emailed code, keeps the rows the first registrant saved. That is often the claimant (signed up with a password, never verified), and the package cannot tell, so set your rows aside instead of deleting them, or put `verified` on the routes that save sensitive data. Listen for `UnverifiedAccountClaimed` (`$user`, `$via`: `otp` or the provider's name), dispatched once per claim inside its transaction, after the removals listed above and before `Verified`: `Event::listen(UnverifiedAccountClaimed::class, fn (UnverifiedAccountClaimed $event) => Bookmark::query()->where('user_id', $event->user->getAuthIdentifier())->update(['set_aside_at' => now()]));`. Never queue the listener; a throw rolls the claim back and answers 500, with the code, state or ID token already spent. Only database writes roll back: files and network calls go in `DB::afterCommit()`. Change and save `$event->user` itself to change the user. A password reset is no claim and dispatches nothing: listen for `Illuminate\Auth\Events\PasswordReset` with `! $event->user->hasVerifiedEmail()`. A replacement for `ResolvesSocialUsers` or `ResolvesOtpUsers` that claims accounts dispatches it itself.
- `CreateUser` accepts an optional `email_verified_at` under every feature set and writes it with `forceFill`, so the published `User` stub's `$fillable` does not matter. A non-null value skips `sendEmailVerificationNotification()`. It is trusted caller input, never request input: `RegisterRequest` has no such rule, and `AuthController::register()` sets it only when a valid invitation sent to the registering address (compared ignoring case) arrived as `invitation` with the `teams` feature on. That registration also joins the team through `AcceptsTeamInvitations`, makes it the current team and adds top-level `joined_team: {id, name}` to the 201; a refusal from the accepter still registers, without the key.

### Device-code sign-in mints without `signInResponse()`

- With `device-code` on, a TV calls `POST auth/device/code` and polls `POST auth/device/token`; a signed-in person decides through `GET auth/device/{user_code}`, `POST .../approve` and `POST .../deny`. See `doc/basics/device-code-sign-in.md`.
- The poll answers the login shape `{data: {token, user}}` or HTTP 400 `{error}` (`authorization_pending`, `slow_down`, `access_denied`, `expired_token`). The mint skips `signInResponse()` on purpose: the approver already proved the account, and a 2FA challenge on a TV could not be answered. It runs once under a row lock, through `createAuthToken($user, $request, name:, abilities:, minutes:)` with `device_code.token_abilities` and `token_lifetime_minutes`, then sends `DeviceSignedInNotification` (database, OneSignal when on, broadcast, mail; `token_id` and `revoke_path` in the row).
- The approver endpoints answer one 404 `invalid_code` for every code that cannot be decided, 422 `code_must_be_typed` for `entry: link` from another network, 423 `step_up_required` for confirmed 2FA without a proof, 403 `forbidden` for a guest, a token that cannot `*` or one older than `device_code.max_token_age`, and 429 `too_many_attempts` from `magic-starter-device-approve`. Never log a `user_code` or `device_code`.
- The host sets `MAGIC_STARTER_DEVICE_CODE_VERIFICATION_URI` (issuing throws without it) and schedules `model:prune --model="AnilcanCakir\MagicStarter\Models\DeviceCode"`; the package schedules neither.
- `device_code.user_code` (`alphabet`, `length`, `group`) reshapes the code and `device_code.verification_uri_complete` (with `{code}`) the QR address; an unusable value throws when a code is issued. The app's `magic_starter.device_code` holds the same shape: change both together. Read the shape through `DeviceUserCodes`, never from its constants, which are the shipped defaults.

### The OTP flow serves two channels through four contracts

- `POST auth/otp/send` and `auth/otp/verify` take exactly one of `phone` (`phone-otp`) and `email` (`email-otp`); with `phone-otp` alone an `email` beside the phone is ignored.
- The send answers `{message, expires_in}`: `expires_in` is `CacheOtpVerifier::TTL_SECONDS`, the same for every recipient, and is not read from a replacement verifier.
- `SendsOtpCodes` is bound to `LogOtpProvider`, which writes the code with `Log::info()` and does nothing else; bind your own for SMS. It never gets an email: `SendsEmailOtpCodes` does, and its default queues a translated mail with an encrypted payload.
- `VerifiesOtpCodes` serves both, with the phone or the lower-cased email as its first argument. `CacheOtpVerifier` passes a code once and refuses it after twice `otp.max_guesses` wrong guesses (the routes give one IP `otp.max_guesses` per code, so a new code starts from zero); a replacement bounds the guesses itself. `CacheOtpVerifier::key()` names the cache entry, `TTL_SECONDS` its life, and `sendKey()` the random id of the latest send, which keys the routes' guess limit and stays when the code is used.
- `ResolvesOtpUsers` decides the account. `otp.registration` (default off) creates a passwordless one for an unknown recipient as a social sign-up does; off, the answer is 404. An account whose email was never verified is claimed as `ResolveSocialUser` claims it; 409 `email_unconfirmed` when it holds a confirmed provider link, belongs to a guest, stores another address than the code went to (an accent-blind MySQL collation), or is an unverified account of a model without `MustVerifyEmail`. A replacement compares the stored address itself, and refuses with `new OtpSignInRefused('code', 'message')`.
- The `magic-starter-otp` limiter also limits sends per recipient across addresses: `otp.max_sends` per `otp.send_window_minutes`, `otp.resend_seconds` apart, and `otp.max_sends_per_day`; one IP gets half of each, rounded up, and `otp.max_sends_per_ip` over all recipients.
- `Support\KeyedHash::of()` stands in for an email, a phone or a device id in a cache or limiter key; never write one as typed.
- A password-less account with no second factor proves itself for a sensitive action with a code: the user resource names the address in `identity_code_channel` (`email` once verified, else `phone` once a real `SendsOtpCodes` is bound, else null), `POST auth/otp/send` sends it, and `POST user/confirm-identity` turns the `code` into the `confirmation_token` that `ConfirmsIdentity` spends.
- Past `otp.max_sends_per_day` a recipient still gets one code an hour, for an IP that sent it none that day, and an IP that entered a right code in the last 30 days keeps its half. A signed-in account sending to its own verified email (`identity_code_channel` is `email`) with its bearer has the same numbers of its own; a phone has not.
- The package builds the bound `SendsOtpCodes` when it serialises a password-less user, so its constructor must not throw or do any work.
- An Apple `account-deleted` notification schedules the account for deletion only when `Support\WaysIn::remain()` finds no password, other active link, mailed code (`email-otp`, a verified address, no Apple relay) or phone code (`phone-otp`, a number even if unproven, your own `SendsOtpCodes` bound, and the account with the lowest key on that number, or any with your own `ResolvesOtpUsers`). Any sign-in in the grace period cancels that, and the purge asks again and un-schedules such an account.

### The auth response (`AuthenticatesUsers`)

- `createAuthToken()` calls `$user->createToken('auth_token')`; the optional `name`, `abilities` and `minutes` arguments (used by the device-code mint) override the name, the `['*']` abilities and the lifetime. When `token_expiration_minutes` (or `remember_me_expiration_minutes` for a `remember_me` sign-in) is a positive number, the token gets that expiry; then `ip_address` and `user_agent` are force-filled onto the package's `PersonalAccessToken`, which carries those columns.
- `token_idle_minutes` (env `MAGIC_STARTER_TOKEN_IDLE`, default off) is beside those lifetimes: `PersonalAccessToken::findToken()` returns null for a token unused for longer than that (`isIdle()`, from its creation when never used), so the request answers 401. It reads Sanctum's `last_used_at` and is off when `sanctum.last_used_at` is `false`. The package schedules the daily `model:prune` of the `idle()` rows while it is on; a host's own token model extends `PersonalAccessToken` to keep the rule.
- `authenticatedResponse()` sets the user resolver on both the injected `$request` and `app('request')`, so a nested resource (`TeamResource`, for example) can call `$request->user()` before Sanctum's middleware has run.
- The envelope is `{data: {user, token}, message}`, plus `data.deletion_cancelled: true` when the sign-in cancelled a scheduled account deletion. On a password login, a one-time code, a social sign-in or a sign-in handoff, a user with confirmed two-factor gets `{two_factor: true, two_factor_token}` instead (see `two-factor.md`); registration and guest sign-in issue the token directly.
