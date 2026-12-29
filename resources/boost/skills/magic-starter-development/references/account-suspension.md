# Account Suspension

## Where to Find It

- State: `src/Support/Suspensions/Suspension.php` (`of()`, `whereSuspended()`, `whereNotSuspended()`), `SuspensionReasons.php`
- Middleware: `src/Http/Middleware/EnforceSuspension.php`, alias `not-suspended`
- Write path: `src/Contracts/SuspendsUsers.php`, `LiftsSuspensions.php`, defaults `src/Actions/SuspendUser.php`, `LiftSuspension.php`
- Columns on `users`: `suspended_at`, `suspended_until`, `suspension_reason`, `suspension_note`
- Panel: `src/Filament/Actions/SuspendUserAction.php`, `LiftSuspensionAction.php`, on the Users resource

## Enable It

`php artisan magic-starter:install --features=suspensions`, then `php artisan migrate`, then add `suspension_note` to `$hidden` on the user model. While the feature is off the alias, the `suspension` key and the panel actions do not exist, and nobody is refused.

## Wire the App

1. Put `not-suspended` on every signed-in route of the app: `->middleware(['auth:sanctum', 'not-suspended'])`. The package guards only its own.
2. Put it on the broadcasting auth route: `Broadcast::routes(['middleware' => ['auth:sanctum', 'not-suspended']])`. An open socket stays open; close it in a `UserSuspended` listener.
3. Keep a route of the app open (a data export) by adding its name to `suspensions.open_routes`, after `...EnforceSuspension::DEFAULT_OPEN_ROUTES`: reading the user, signing out, deleting the account, confirming an identity, switching the current team, and reading billing, the portal and cancelling. Checkout and swap stay refused.
4. Name the app's own reasons in `suspensions.reasons`: a backed enum that implements `DescribesSuspension` (`label()` for staff, `message()` for the person). Anything else stops the boot.
5. Send mail from `UserSuspended` and `UserSuspensionLifted`; the package sends none.
6. To let staff choose only among set lengths in the panel, set `suspensions.lengths` to days, `null` for no end: `[7, 30, null]`. Null, the default, keeps the date picker. It narrows the panel form only, not your calls to `SuspendsUsers`.

A suspended account gets 403 `{code: "account_suspended", reason, message, until, appeal_url}`, and `GET auth/user` carries the same keys without `code` under `suspension`.

## What to Watch For

- Sign-in works for a suspended account and answers as usual. Never refuse or mention a suspension on a public route: that tells a stranger about the account.
- The state is worked out on each read. No job ends a suspension and no event fires when it ends, so never query `suspended_at` alone; use `Suspension`.
- Change it through the contracts, never with `$user->update()`, which fires no event. They refuse the actor's own account but do not check that the actor is staff.
- `DELETE user` can still answer 422. For `subscription_active` and `team_has_active_subscription` the account cancels (a card subscription refuses until the paid period is over). For `owns_shared_teams` staff hand the team over, or the app opens `magic-starter.teams.destroy` and `magic-starter.teams.members.destroy`, which are closed by default.
- `suspension_note` is for staff. Never put it in an API answer.
- `serializeUserUsing` can override the `suspension` key; leave it alone.
- A suspended user has no panel access, whatever `authorizeUsing()` answers.
