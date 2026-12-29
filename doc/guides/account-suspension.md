# Account Suspension

How staff suspend an account from the admin panel, for a reason and with or without an end, while the server refuses its signed-in routes.

- [Quick Reference](#quick-reference)
- [Introduction](#introduction)
- [Enabling](#enabling)
- [The Answer](#the-answer)
- [What Stays Open](#what-stays-open)
- [Your Own Routes](#your-own-routes)
- [Broadcast Channels](#broadcast-channels)
- [Your Own Reasons](#your-own-reasons)
- [The End](#the-end)
- [The Panel](#the-panel)
  - [Fixed Lengths](#fixed-lengths)
- [In Code](#in-code)
- [Events](#events)
- [Gotchas](#gotchas)
- [Related Documentation](#related-documentation)

<a name="quick-reference"></a>
## Quick Reference

```php
Route::post('photos', StorePhotoController::class)->middleware(['auth:sanctum', 'not-suspended']);
```

| Item | Value |
|:-----|:------|
| Feature | `Features::suspensions()`, then `php artisan magic-starter:install --features=suspensions` and `php artisan migrate`. Off by default. |
| Enforce | Every signed-in route of the package, and `not-suspended` on yours: a 403 `account_suspended`. |
| Read | `Suspension::of($user)`, null when the account is not suspended now. |
| Client | `suspension` in `GET auth/user`, only while there is one. |
| Reasons | `magic-starter.suspensions.reasons`, a backed enum that implements `DescribesSuspension`. |
| Appeal | `magic-starter.suspensions.appeal_url` (env `MAGIC_STARTER_SUSPENSION_APPEAL_URL`), default `null`. |
| Lengths | `magic-starter.suspensions.lengths`, default `null`: a date picker. A list of days fixes [the choices](#fixed-lengths). |
| Open routes | `magic-starter.suspensions.open_routes`, a list of route names. |
| Write | The `SuspendsUsers` and `LiftsSuspensions` contracts. |
| Events | `UserSuspended` and `UserSuspensionLifted`. |

<a name="introduction"></a>
## Introduction

Someone sends spam, or an account looks taken over, and it has to stop now without being deleted. Revoking its tokens does not do that: the person signs in again. A suspension sits on the account, so every token is refused, one issued a minute from now included.

The person can still sign in, because that is how they learn what happened: the app reads who they are and why they are refused, and they can appeal, sign out, cancel a subscription or delete the account.

No public route tells anyone that an account is suspended. A sign-in form answers a wrong password the way it does for an address nobody uses; only a request that has proven who it is gets the 403.

---

<a name="enabling"></a>
## Enabling

```php
// config/magic-starter.php
'features' => [
    Features::suspensions(),
],
```

Publish the migration, `add_suspension_columns_to_users_table.php`, and run it before the feature is on in production:

```bash
php artisan magic-starter:install --features=suspensions
php artisan migrate
```

It adds `suspended_at`, `suspended_until`, `suspension_reason` and `suspension_note` to `users`, with integer keys and with UUIDs.

Then hide the internal note on your user model, so that no code of yours that serialises a user publishes it. The package's own answers never carry it:

```php
protected $hidden = [
    'password',
    'remember_token',
    'suspension_note',
];
```

While the feature is off there is no `not-suspended` alias, no `suspension` key and nothing in the panel, and an account suspended earlier is not refused. A route that names the alias then fails, rather than run unguarded. For a route that has to work with the feature on and off, name `AnilcanCakir\MagicStarter\Http\Middleware\EnforceSuspension::class`.

---

<a name="the-answer"></a>
## The Answer

A suspended account gets `403 Forbidden`:

```json
{
  "code": "account_suspended",
  "reason": "spam",
  "message": "Your account is suspended for sending spam.",
  "until": "2030-02-01T08:30:00Z",
  "appeal_url": "https://example.com/appeal"
}
```

| Key | Meaning |
|:----|:--------|
| `code` | Always `account_suspended`. Branch on it and not on the status. |
| `reason` | The value of the reason, for an app that writes its own sentence. |
| `message` | The sentence for the reason, in the current locale. |
| `until` | The end as ISO 8601 in UTC, or `null` for a suspension without an end. |
| `appeal_url` | The configured address, or `null`. |

`GET auth/user`, and the `user` of a sign-in answer, carry the same keys without `code` under `suspension`. The key is missing when the account is not suspended.

The sentence uses the locale the application has when the middleware runs, so your locale middleware belongs in `magic-starter.route_middleware`.

---

<a name="what-stays-open"></a>
## What Stays Open

`open_routes` lists route names, and `*` matches any part of one. The package's defaults:

| Route name | Route |
|:-----------|:------|
| `magic-starter.auth.user` | `GET auth/user` |
| `magic-starter.auth.logout` | `POST auth/logout` |
| `magic-starter.user.destroy` | `DELETE user` (and `POST user`) |
| `magic-starter.user.confirm-identity` | `POST user/confirm-identity`, the proof an account without a password sends to be deleted |
| `magic-starter.user.current-team` | `PUT user/current-team`, because the billing routes act on the current team |
| `magic-starter.billing.show` | `GET billing` |
| `magic-starter.billing.portal` | `GET billing/portal` |
| `magic-starter.billing.cancel` | `POST billing/cancel` |

Taking a scheduled deletion back needs no entry: a sign-in does it. The social flow's `confirm` intent, the other way to that proof, stays open too, while its `connect` intent is refused.

The package's checkout and plan change routes are refused. The policies still decide on an open route: only the owner of a billed team cancels its subscription.

The portal is Stripe's page and offers what your Stripe portal configuration allows: renewing a cancelled subscription and changing the card by default, switching plans if you turned that on. The account stays refused in the app whatever it pays there. Leave `magic-starter.billing.portal` out of `open_routes` to keep only `POST billing/cancel`.

Keep the defaults and add your own, a data export for example:

```php
use AnilcanCakir\MagicStarter\Http\Middleware\EnforceSuspension;

'suspensions' => [
    'appeal_url' => env('MAGIC_STARTER_SUSPENSION_APPEAL_URL'),
    'open_routes' => [
        ...EnforceSuspension::DEFAULT_OPEN_ROUTES,
        'account.export',
    ],
],
```

A block without `reasons` or `open_routes` keeps the defaults of that key. One without `appeal_url` sends no address and does not read the env variable. An empty `open_routes` closes every route.

### When the Deletion Is Refused

An open deletion can still be [refused](../basics/account-deletion.md#refusals) with a 422, for a suspended account as for any other:

| Code | The way out |
|:-----|:------------|
| `subscription_active`, `team_has_active_subscription` | Cancelling is open, with `POST billing/cancel` or in the portal. For a team that is not the current one, `PUT user/current-team` comes first. A card subscription refuses the deletion until the paid period is over; the account can be deleted after that. A store subscription is cancelled in the store: `POST billing/cancel` answers 409 `managed_by_store`. With [`account_deletion.billing`](../basics/account-deletion.md#releasing-billing) set to `release`, the deletion ends the user's own card subscription itself. |
| `owns_shared_teams` | Staff hand the team over on its page in the panel, or you open the two routes below. With [`hand_on_shared_teams`](../basics/account-deletion.md#handing-on-shared-teams) on, the refusal does not exist. |

The two team routes are closed by default, because they act on what other people use. Add their names to `open_routes` to let a suspended owner delete the team or remove its members:

| Route name | Route |
|:-----------|:------|
| `magic-starter.teams.destroy` | `DELETE teams/{team}` |
| `magic-starter.teams.members.destroy` | `DELETE teams/{team}/members/{user}` |

---

<a name="your-own-routes"></a>
## Your Own Routes

The package guards the routes it registers. Put `not-suspended` on every signed-in route of your own:

```php
Route::middleware(['auth:sanctum', 'not-suspended'])->group(function (): void {
    Route::apiResource('recipes', RecipeController::class);
});
```

It runs after the authentication whatever the order you write, and passes a request without a caller on.

---

<a name="broadcast-channels"></a>
## Broadcast Channels

The package registers no broadcasting auth route, so yours needs the alias, or a suspended account keeps joining private channels:

```php
Broadcast::routes(['middleware' => ['auth:sanctum', 'not-suspended']]);
```

A socket that is already open stays open, because its channel was authorised before. Close it in a `UserSuspended` listener when your broadcaster can end a user's connections.

---

<a name="your-own-reasons"></a>
## Your Own Reasons

The default enum, `AnilcanCakir\MagicStarter\Enums\SuspensionReason`, has `spam`, `abuse`, `impersonation`, `security` and `other`, with sentences in English and Turkish under `magic-starter::suspensions`. To use your own, implement the contract on a backed enum and name it in `suspensions.reasons`:

```php
use AnilcanCakir\MagicStarter\Contracts\DescribesSuspension;

enum SuspensionReason: string implements DescribesSuspension
{
    case CHARGEBACK = 'chargeback';

    // What staff choose from.
    public function label(): string
    {
        return __('suspensions.chargeback.label');
    }

    // What the suspended person reads.
    public function message(): string
    {
        return __('suspensions.chargeback.message');
    }
}
```

With the feature on, the application refuses to boot when the class is anything else. The value is stored on the account: once a case is removed, an account suspended for it stays suspended and gets a general sentence.

---

<a name="the-end"></a>
## The End

A suspension runs while `suspended_at` is set and `suspended_until` is empty or still ahead. Both are read on each request, so the account passes again at its end without a job, and no event fires at that moment. The columns keep the ended suspension until the next one replaces it.

---

<a name="the-panel"></a>
## The Panel

The user's page and each row of the user list have two actions:

- **Suspend** takes a reason, an end and an optional internal note of up to 2000 characters. On an account that is suspended it opens on what is stored, and saving replaces it.
- **Lift suspension** shows while a suspension runs.

The list also has a badge with the reason and a filter. Nobody can suspend themselves, and a suspended member of staff cannot enter the panel, an `authorizeUsing()` callback included, or they could lift their own suspension. Everything else follows [who can enter the panel](../basics/admin-panel.md#who-can-enter).

With the [audit trail](../basics/audit.md) on, each change is recorded as `admin.user.suspended`, with the reason, the end and the note, or `admin.user.suspension_lifted`, with who made it.

<a name="fixed-lengths"></a>
### Fixed Lengths

By default the end is a date and time staff pick, and leaving it empty means no end. To let them choose only among set lengths, list them in days, with `null` for no end:

```php
'suspensions' => [
    'lengths' => [7, 30, null],
],
```

The form then shows a choice instead of the picker, and the server refuses a value it does not offer. A running suspension whose end no listed length describes opens on **Keep the current end**, so saving a new note or reason does not move it. With suspensions on, the application refuses to boot on an entry that is not a positive whole number or `null`, a number written as a string included.

The list narrows the panel's form only. `SuspendsUsers` still takes any future end from your own code.

---

<a name="in-code"></a>
## In Code

```php
use AnilcanCakir\MagicStarter\Contracts\LiftsSuspensions;
use AnilcanCakir\MagicStarter\Contracts\SuspendsUsers;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;

app(SuspendsUsers::class)->suspend($staff, $user, [
    'reason' => 'spam',
    'until' => now()->addWeek(),
    'note' => 'Three reports in one day.',
]);

Suspension::of($user)?->until;
Suspension::whereNotSuspended(User::query())->count();

app(LiftsSuspensions::class)->lift($staff, $user);
```

The contracts refuse bad input and the actor's own account with a `ValidationException`. They do not check that the actor is staff: the panel does, and any other caller must. A write to the columns that goes around them fires no event.

---

<a name="events"></a>
## Events

| Event | When |
|:------|:-----|
| `AnilcanCakir\MagicStarter\Events\UserSuspended` | An account was suspended, or its running suspension changed. |
| `AnilcanCakir\MagicStarter\Events\UserSuspensionLifted` | Staff lifted a suspension. Not at an end that passed. |

Both carry `$user` and `$actor` and are dispatched after the transaction commits. The package sends no mail about either, so listen here to send yours.

<a name="gotchas"></a>
## Gotchas

| Mistake | Fix |
|:--------|:----|
| Turning the feature on and guarding none of your own routes | The package guards only its own. Add `not-suspended` to yours and to the broadcasting auth route. |
| Turning the feature off while routes name the alias | Remove the alias from the routes first, or name `EnforceSuspension::class`. |
| Emptying `open_routes`, or listing only your own | The account can no longer sign out, cancel its subscription or be deleted by its owner. Keep `EnforceSuspension::DEFAULT_OPEN_ROUTES` in the list. |
| Treating the 403 as a lost permission or an ended session | Read `code`. The token is good, and signing the person out hides the reason from them. |
| Suspending a guest to keep a person out | A new guest session is a new account. The suspended guest cannot be claimed into another account, but nothing ties the next one to it. |
| Expecting a suspension to outlive the account | Deleting the account deletes the suspension, and the address can register again. |

<a name="related-documentation"></a>
## Related Documentation

- [Admin Panel](../basics/admin-panel.md): who can enter it, and the Users resource.
- [Authentication](../basics/authentication.md#current-user): the `GET auth/user` answer.
- [Account Deletion](../basics/account-deletion.md): what a suspended account can still do.
- [Audit Trail](../basics/audit.md): where each change is recorded.
- [Configuration](../getting-started/configuration.md): the `suspensions` feature toggle and its keys.
