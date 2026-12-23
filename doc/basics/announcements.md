# Announcements

Time-boxed in-app notices that staff publish per locale and audience in the admin panel and that a client reads from one public endpoint.

- [Quick Reference](#quick-reference)
- [Introduction](#introduction)
- [Enabling](#enabling)
- [Managing Announcements](#managing-announcements)
- [History](#history)
- [List Announcements](#list-announcements)
- [Reading Announcements in Your Own Code](#in-process)
- [Audiences of Your Own](#host-audiences)
- [Overriding the Actions](#overriding-the-actions)
- [Gotchas](#gotchas)
- [Related Documentation](#related-documentation)

<a name="quick-reference"></a>
## Quick Reference

| Item | Value |
|:-----|:------|
| Feature | `Features::announcements()`, then `php artisan magic-starter:install --features=announcements` and `php artisan migrate`. |
| Endpoint | `GET {prefix}/announcements?platform=ios`, public, 60 requests a minute per IP. A bearer token is optional. |
| Answer | The notices live now for the caller, newest first, in the request's locale. |
| In-process | `AnnouncementFeed::liveFor($user, $platform)` returns the same notices. |
| Staff | An Announcements resource in the admin panel, under the key `announcements`. |
| Override | `CreatesAnnouncements`, `UpdatesAnnouncements` and `DeletesAnnouncements`. Optional: `ResolvesAnnouncementAudience`. |

<a name="introduction"></a>
## Introduction

An announcement tells the people using the app something for a while: planned maintenance, an outage, a change of terms. Staff write it once, choose who sees it and set when it starts and ends. No deploy is needed to show it or to take it down.

It is not a push notification. A client sees a notice when it asks for it.

---

<a name="enabling"></a>
## Enabling

Announcements are opt-in:

```php
// config/magic-starter.php
'features' => [
    Features::announcements(),
],
```

Run `php artisan magic-starter:install --features=announcements` to publish the two migrations, then `php artisan migrate`. To add them by hand, copy the files:

```bash
for name in create_announcements_table create_announcement_changes_table; do
    cp "vendor/anilcancakir/magic-starter-laravel/database/migrations/$name.php" \
        "database/migrations/$(date +%Y_%m_%d_%H%M%S)_$name.php"
done
php artisan migrate
```

An application that used announcements before their history existed copies `create_announcement_changes_table` only. Until that migration has run, every write works as before, no history is kept and the panel shows none.

Do not publish the `magic-starter-migrations` tag for this, because that tag publishes the migrations of every feature.

While the feature is off, the route is not registered and the panel shows no resource. The public settings endpoint reports `features.announcements`, so a client can tell whether to ask.

The first migration creates `announcements`:

| Column | Type | Description |
|--------|------|-------------|
| `id` | string | Primary key (UUID or integer per app config). |
| `title` | json | Plain text per locale, at most 120 characters each. |
| `body` | json | Plain text per locale, at most 1000 characters each. |
| `severity` | string | `info` or `warning`. |
| `audience` | string | `everyone`, `guests`, `signed_in` or a key of [your own](#host-audiences). |
| `platforms` | json\|null | Any of `ios`, `android` and `web`; `null` means all of them. |
| `dismissible` | boolean | Whether the client offers to close the notice. |
| `starts_at` | datetime | First moment the notice is live, in UTC. |
| `ends_at` | datetime | First moment it no longer is, in UTC. |
| `created_by`, `updated_by` | string\|null | The staff users who wrote it and changed it last. |
| `deleted_at` | timestamp\|null | When it was withdrawn. |

The second one creates `announcement_changes`, the [history](#history):

| Column | Type | Description |
|--------|------|-------------|
| `id` | string | Primary key (UUID or integer per app config). |
| `announcement_id` | string | The notice that changed. |
| `changed_by` | string\|null | The staff user who changed it, `null` once that account is deleted. |
| `old_state` | json\|null | The notice before the change, `null` when it was created. |
| `new_state` | json\|null | The notice after the change, `null` when it was withdrawn or deleted for good. |
| `created_at` | timestamp\|null | When it was changed. |

---

<a name="managing-announcements"></a>
## Managing Announcements

With the feature on, the admin panel mounts an Announcements resource under the key `announcements`. Staff create, edit and delete notices there.

- The title and the body in `defaults.locale` are required. The other supported locales are optional.
- Both ends of the window are required, and `ends_at` has to be after `starts_at`. The pickers show the panel's [time zone](admin-panel.md#configuring-the-plugin) for the staff user; the database keeps UTC whatever `app.timezone` says.
- Leaving the platforms empty shows the notice on every platform.
- Deleting withdraws the notice at once. It is a soft delete: the row stays with whoever withdrew it in `updated_by`, staff can still read it through the list's trashed filter, and it cannot be edited or published again.

Drop the resource with `->withoutResources(['announcements'])`, or swap it with `->resource('announcements', AnnouncementResource::class)`. See [Admin Panel](admin-panel.md#configuring-the-plugin) for the other plugin options. Every write the panel makes goes through the [action contracts](#overriding-the-actions) below.

<a name="history"></a>
### History

The edit page and the page of a withdrawn notice show a History table, newest change first: when, who, and each value that changed, before and after. A created notice lists every value under After, a withdrawn one under Before.

- One row is written per create, update and delete, in the transaction of the change, so neither is stored without the other. A save that changes nothing and a refused write leave no row, and a listener that cancels the row makes the change fail with a `RuntimeException`.
- A state holds `title`, `body`, `severity`, `audience`, `platforms`, `dismissible`, `starts_at` and `ends_at`.
- Deleting a staff account empties `changed_by` and keeps the row.
- The history of a notice from before it existed starts with the next change. The package prunes no row.

Read it in your own code through `$announcement->changes()`.

---

<a name="list-announcements"></a>
## List Announcements

**`GET /announcements`**

Returns the notices live now for the caller, newest first by `starts_at`. The route sits under `magic-starter.route_prefix` and is throttled to 60 requests a minute per IP, IPv6 by /64 (the `magic-starter-announcements` rate limiter).

| Query | Description |
|-------|-------------|
| `platform` | Optional. `ios`, `android` or `web`. |

### Response

```json
{
    "data": [
        {
            "id": "9f0c2a1e-5f0b-4c55-9a51-0d5b7d0e8a11",
            "severity": "warning",
            "title": "Maintenance tonight",
            "body": "The app is unavailable from 05:00 to 06:00 UTC.",
            "dismissible": true,
            "ends_at": "2027-01-10T06:00:00Z"
        }
    ]
}
```

> [!WARNING]
> `title` and `body` are plain text, answered exactly as staff typed them. A client must not render them as HTML.

### Rules

- A notice is live from `starts_at` on and until just before `ends_at`.
- The audience comes from the token and never from a parameter. A valid bearer token makes the caller signed in. No token, an invalid one, an expired one and one without the `required_ability` all read as a guest; none of them answers 401.
- An app whose `magic-starter.route_middleware` starts a session (Sanctum's stateful middleware for a first-party web app) has its session user signed in here too, whatever token the request carries, as on every route behind `auth:sanctum`.
- A [guest account](authentication.md) counts as a guest, although it holds a token.
- With `platform` absent or not one of the three values, only notices without a platform filter are returned.
- The text is in the request's locale (`app()->getLocale()`). A locale that is not in `magic-starter.supported_locales`, or that staff left empty, gets the `defaults.locale` text. The package sets no locale itself: put the middleware that does into `magic-starter.route_middleware`.
- The answer differs per caller, so it is sent with `Cache-Control: private, no-store`.

The server does not remember who closed a notice. Keep the ids of dismissed notices on the device.

---

<a name="in-process"></a>
## Reading Announcements in Your Own Code

An app that already serves a config or start-up endpoint can put the notices there instead of asking a client for a second request. `AnnouncementFeed::liveFor()` is what `GET /announcements` itself uses:

```php
use AnilcanCakir\MagicStarter\Enums\AnnouncementPlatform;
use AnilcanCakir\MagicStarter\Http\Middleware\RequireTokenAbility;
use AnilcanCakir\MagicStarter\Http\Resources\AnnouncementResource;
use AnilcanCakir\MagicStarter\Support\AnnouncementFeed;

$announcements = AnnouncementFeed::liveFor(
    RequireTokenAbility::bearer(),
    AnnouncementPlatform::tryFrom($request->string('platform')->toString()),
);

return response()
    ->json(['announcements' => AnnouncementResource::collection($announcements)])
    ->header('Cache-Control', 'private, no-store');
```

`RequireTokenAbility::bearer()` reads the optional token of a public route; behind `auth:sanctum`, pass `$request->user()`. The method returns `Announcement` models, and `AnnouncementResource` shapes them as the endpoint does. It reads the table, so call it only while `Features::hasAnnouncementFeatures()` is true, and never keep its answer in a cache callers share.

---

<a name="host-audiences"></a>
## Audiences of Your Own

To address people only your app can tell apart, name the audience in config and bind a resolver that decides who belongs to it:

```php
// config/magic-starter.php
'announcements' => [
    'audiences' => [
        'paid' => 'Paid members',
    ],
],
```

The key is what the row stores, at most 64 characters. The value is the name staff read in the panel, and may be a translation key.

```php
use AnilcanCakir\MagicStarter\Contracts\ResolvesAnnouncementAudience;
use Illuminate\Contracts\Auth\Authenticatable;

class AnnouncementAudienceResolver implements ResolvesAnnouncementAudience
{
    public function includes(?Authenticatable $user, string $audience): bool
    {
        return match ($audience) {
            'paid' => $user?->onTier('pro') ?? false,
            default => false,
        };
    }
}

// App\Providers\AppServiceProvider::register()
$this->app->bind(ResolvesAnnouncementAudience::class, AnnouncementAudienceResolver::class);
```

- The resolver gets the user, or `null` without a valid token. A guest account is passed as it is.
- It is asked once per audience and request, and never for `everyone`, `guests` or `signed_in`.
- When it throws, the notices of that audience are hidden and the error is logged once per process. The rest of the feed is answered as usual.
- With no resolver bound, or with the key removed from config, staff cannot pick the audience and a notice that already has it is hidden.

---

<a name="overriding-the-actions"></a>
## Overriding the Actions

The panel writes announcements through three contracts. Bind your own to change what a create, an update or a delete does:

| Contract | Method |
|----------|--------|
| `CreatesAnnouncements` | `create(Authenticatable $user, array $input): Model` |
| `UpdatesAnnouncements` | `update(Authenticatable $user, Model $announcement, array $input): void` |
| `DeletesAnnouncements` | `delete(Authenticatable $user, Model $announcement): void` |

```php
// App\Providers\AppServiceProvider::register()
$this->app->bind(CreatesAnnouncements::class, \App\Actions\CreateAnnouncement::class);
```

Bind in `register()`, not `boot()`. The default update action validates through the default create action, so bind both when you change the rules. The actions do not check who calls them: the panel's gate does, so authorise the user yourself before you call one from your own code.

A model event of your app that returns `false` stops the write. The default actions then store nothing and throw a `ValidationException`, which the panel shows as a notification.

The default actions write the [history](#history). An action of your own that does not call them keeps it with `$announcement->recordChange($user, $before)`, in the transaction of the change: `$before` is `$announcement->historyState()` read from the locked row before the write, and `null` for a new notice.

<a name="gotchas"></a>
## Gotchas

| Mistake | Fix |
|:--------|:----|
| Rendering `title` or `body` as HTML | They are plain text. Show them in a text widget or escape them. |
| Sending the audience or a user id as a parameter | It is ignored. Send the bearer token. |
| A platform-limited notice never shows | Send `platform`. Without it only notices for every platform are answered. |
| Every notice comes in the default locale | Set the locale from the request in a middleware listed in `magic-starter.route_middleware`. |
| Expecting a deleted notice to be gone from the table | It is a soft delete, so its trace stays. |
| Binding the action contracts in `boot()` | Bind in `register()`. |

<a name="related-documentation"></a>
## Related Documentation

- [Admin Panel](./admin-panel.md): mounting, swapping or dropping the Announcements resource.
- [Releases](./releases.md): release notes, the other public feed staff write.
- [Profile](./profile.md): the settings endpoint that reports `features.announcements`.
- [Configuration](../getting-started/configuration.md): the `announcements` feature toggle.
- [Action Contracts](../architecture/action-contracts.md): how a binding replaces a default action.
