# Releases

Release notes that staff write per app version in the admin panel and that any client reads from one public endpoint.

- [Quick Reference](#quick-reference)
- [Introduction](#introduction)
- [Enabling](#enabling)
- [Managing Releases](#managing-releases)
    - [Every locale on a published release](#every-locale-on-a-published-release)
- [Minimum Supported Build](#minimum-supported-build)
- [List Releases](#list-releases)
- [Configuration](#configuration)
- [Overriding the Actions](#overriding-the-actions)
- [Gotchas](#gotchas)
- [Related Documentation](#related-documentation)

<a name="quick-reference"></a>
## Quick Reference

| Item | Value |
|:-----|:------|
| Feature | `Features::releases()`, then `php artisan magic-starter:install --features=releases` and `php artisan migrate`. |
| Endpoint | `GET {prefix}/releases`, no authentication, 60 requests a minute per IP. |
| Answer | Published releases newest first, at most `releases.limit` (50 by default), `meta.latest_build` and `meta.minimum_build`, each with an `ios` and an `android` value that may be `null`. |
| Staff | A Releases resource in the admin panel, under the key `releases`, with a "Minimum supported build" form. |
| Override | `CreatesAppReleases`, `UpdatesAppReleases`, `DeletesAppReleases` and `UpdatesMinimumBuilds`. |

<a name="introduction"></a>
## Introduction

The releases module lets staff write the release notes of each app version and lets any client read the published ones. A mobile app can show "What's new" after an update, and compare its own build number with the latest one to decide whether to suggest an update.

Staff curate releases in the [admin panel](admin-panel.md). Clients read them from one public endpoint, `GET /releases`. A web deploy is not a release: only a version you ship to a store belongs here.

---

<a name="enabling"></a>
## Enabling

Releases are opt-in:

```php
// config/magic-starter.php
'features' => [
    Features::releases(),
],
```

Run `php artisan magic-starter:install --features=releases` to publish the migrations, then `php artisan migrate`. To publish them by hand, use the `magic-starter-migrations` tag:

```bash
php artisan vendor:publish --tag=magic-starter-migrations
```

While the feature is off, the route is not registered. With it on, the public settings endpoint reports `features.releases`, so a client can tell whether the server keeps release notes at all.

The migration creates `app_releases`:

| Column | Type | Description |
|--------|------|-------------|
| `id` | string | Primary key (UUID or integer per app config). |
| `version` | string | Unique, `MAJOR.MINOR.PATCH`, for example `1.1.0`. |
| `status` | string | `draft` or `published`. |
| `published_at` | timestamp\|null | When the release became visible. |
| `ios_build` | integer\|null | The iOS build number of this version. |
| `android_build` | integer\|null | The Android build number of this version. |
| `items` | json | The notes: a list of `{ type, text }` entries. |

It also creates the two tables of the [minimum supported build](#minimum-supported-build):

| Table | Columns | Holds |
|:------|:--------|:------|
| `release_minimum_builds` | `platform` (unique, `ios` or `android`), `build`, `updated_by`, timestamps | The minimum staff stored, one row per platform; a null `build` is "no minimum". |
| `release_minimum_build_changes` | `platform`, `old`, `new`, `changed_by`, `created_at` | One row per change. Written whether or not the `audit` feature is on. |

---

<a name="managing-releases"></a>
## Managing Releases

With the feature on, the admin panel mounts a Releases resource under the key `releases`. Staff create, edit and delete releases there, and each one is either a draft or published.

- A draft is never returned by the endpoint.
- Publishing with an empty `published_at` stamps the current time.
- A `published_at` in the future is refused. There is no scheduling: a release is visible from the moment it is published.
- With [`releases.require_all_locales`](#every-locale-on-a-published-release) on, publishing needs every item in every supported locale.

Drop the resource with `->withoutResources(['releases'])`, or swap it with `->resource('releases', ReleaseResource::class)`:

```php
->plugin(
    MagicStarterPlugin::make()->resource('releases', \App\Filament\Resources\Releases\ReleaseResource::class)
)
```

See [Admin Panel](admin-panel.md#configuring-the-plugin) for the other plugin options. Every write the panel makes goes through the [action contracts](#overriding-the-actions) below.

<a name="every-locale-on-a-published-release"></a>
### Every locale on a published release

An app that promises its notes in every language it ships can hold a published release to that. It is off by default:

```php
'releases' => [
    'require_all_locales' => true,
],
```

With it on, a release saved as `published` needs a text for every entry of `supported_locales` on every item. The check is part of `CreatesAppReleases` and `UpdatesAppReleases`, so a seeder or a command of yours that writes through them is held to it like the panel (a direct `AppRelease::create()` is not checked); a refusal is a `ValidationException` naming each missing field by its list position, such as `items.1.text.en`. In the panel, choosing `published` marks the other locales as required and shows the message beside each empty field.

A draft may keep its gaps, and publishing it is when they are asked for. Turning the key on changes no stored release: one already published with a gap needs the missing texts at its next save.

<a name="minimum-supported-build"></a>
## Minimum Supported Build

The list page carries a "Minimum supported build" form with one field per platform. It opens on the values clients read now, names the latest published build of each platform, and writes through `UpdatesMinimumBuilds`:

```php
app(UpdatesMinimumBuilds::class)->update($staff, ['ios' => 118, 'android' => null]);
```

- A stored value wins over `releases.minimum_build`, and shows on the next request: it is read outside the cached response body. A platform nobody set follows the config value.
- A value is a whole number from 1 to 2147483647, or null for no minimum. A stored null wins over the config value too.
- A minimum above the latest published build of its platform is refused, so a platform with no published build accepts no minimum. Publish the release first, then raise the minimum.
- A platform left out of the input is not touched, and a value equal to the one clients already read writes nothing. The form sends only the platforms you changed since you opened it.
- After you withdraw or delete a release, lower the minimum if it points at that build: nothing does it for you.
- Every change adds a row to `release_minimum_build_changes` with the user and both values, in the same transaction as the value.

---

<a name="list-releases"></a>
## List Releases

**`GET /releases`**

Returns the published releases, newest first. The route sits under `magic-starter.route_prefix` and needs no authentication, so a client can call it before sign-in.

The route is throttled to 60 requests per minute per IP (the `magic-starter-releases` rate limiter). The answer is cached for one hour and refreshed after every save or delete, so a change staff make shows on the next request instead of an hour later.

### Response

```json
{
    "data": [
        {
            "version": "1.1.0",
            "published_at": "2026-10-20T09:00:00.000000Z",
            "ios_build": 15,
            "android_build": 15,
            "items": [
                {
                    "type": "new",
                    "text": {
                        "en": "...",
                        "tr": "..."
                    }
                }
            ]
        }
    ],
    "meta": {
        "latest_build": {
            "ios": 15,
            "android": 15
        },
        "minimum_build": {
            "ios": null,
            "android": 12
        }
    }
}
```

### Rules

- Only published releases are returned.
- Releases are ordered by `published_at`, newest first, then by id.
- At most `releases.limit` releases are returned.
- `type` is one of `new`, `improved` or `fixed`.
- `text` carries every key of `magic-starter.supported_locales`. A locale the staff left empty shows the `defaults.locale` text, so a client can read its own locale without a fallback of its own.
- Writing a release through `CreatesAppReleases` or `UpdatesAppReleases`, only the `defaults.locale` text is required. A supported locale you send as a blank string is refused; leave it out, or send `null`, to use the default text.
- `meta.latest_build.ios` and `meta.latest_build.android` hold the highest build number across all published releases, not only the ones in `data`. Each is `null` when no published release carries a build for that platform.
- `meta.minimum_build.ios` and `meta.minimum_build.android` hold the lowest build of that platform the app still supports: the value [staff stored](#minimum-supported-build), else `releases.minimum_build`. Each is `null` when neither sets a minimum for that platform. The server only reports it: the app compares its own build with it, for instance to show a required-update screen. It is read outside the cached response body, so a change does not wait for that cache; with `php artisan config:cache` in production, rebuild the config cache after changing the env value, and reload long-lived workers (`php artisan octane:reload` under Octane) so they boot with the new value.

---

<a name="configuration"></a>
## Configuration

```php
// config/magic-starter.php
'releases' => [
    'limit' => 50,
    'minimum_build' => [
        'ios' => env('MAGIC_STARTER_RELEASES_MINIMUM_IOS_BUILD'),
        'android' => env('MAGIC_STARTER_RELEASES_MINIMUM_ANDROID_BUILD'),
    ],
],
```

| Key | Default | Description |
|-----|---------|-------------|
| `releases.limit` | `50` | The most releases the endpoint returns. |
| `releases.require_all_locales` | `false` | Refuse a [published release with a supported locale missing](#every-locale-on-a-published-release). A published config without the key reads as `false`. |
| `releases.minimum_build.ios` | `null` (`MAGIC_STARTER_RELEASES_MINIMUM_IOS_BUILD`) | The lowest iOS build still supported, reported as `meta.minimum_build.ios`. A whole number from 1 to 2147483647; anything else makes the endpoint throw. |
| `releases.minimum_build.android` | `null` (`MAGIC_STARTER_RELEASES_MINIMUM_ANDROID_BUILD`) | The same for Android, reported as `meta.minimum_build.android`. |

> [!WARNING]
> Laravel merges a published config with the package default one level deep, so a `config/magic-starter.php` published before `minimum_build` existed keeps its own `releases` array, and the two env values never reach it. Copy the `minimum_build` block above into that array; until then both minimums stay `null`.

---

<a name="overriding-the-actions"></a>
## Overriding the Actions

The panel writes releases and minimum builds through these contracts. Bind your own to change what a write does:

| Contract | Method |
|----------|--------|
| `CreatesAppReleases` | `create(Authenticatable $user, array $input): Model` |
| `UpdatesAppReleases` | `update(Authenticatable $user, Model $release, array $input): void` |
| `DeletesAppReleases` | `delete(Authenticatable $user, Model $release): void` |
| `UpdatesMinimumBuilds` | `update(Authenticatable $user, array $input): void` |

```php
// App\Providers\AppServiceProvider::register()
$this->app->bind(CreatesAppReleases::class, \App\Actions\CreateAppRelease::class);
```

Bind in `register()`, not `boot()`. The default update action validates through the default create action, so bind both when you change the rules.

<a name="gotchas"></a>
## Gotchas

| Mistake | Fix |
|:--------|:----|
| Treating a web deploy as a release | Only a version you ship to a store belongs here. |
| Expecting a draft on the endpoint | A draft is never returned. Publish it first. |
| Scheduling a release with a future `published_at` | It is refused; a release is visible from the moment it is published. |
| Reading `meta.latest_build` as the newest entry of `data` | It holds the highest build across every published release, not only the ones in `data`. |
| Binding the action contracts in `boot()` | Bind in `register()`. |
| Changing the env minimum after staff stored one | The stored value wins; change it in the admin panel. |
| Upgrading without migrating | The endpoint keeps answering the config values, and saving from the panel fails until you publish and run the two minimum build migrations. |

<a name="related-documentation"></a>
## Related Documentation

- [Admin Panel](./admin-panel.md): mounting, swapping or dropping the Releases resource.
- [Profile](./profile.md): the settings endpoint that reports `features.releases`.
- [Configuration](../getting-started/configuration.md): the `releases` feature toggle.
- [Action Contracts](../architecture/action-contracts.md): how a binding replaces a default action.
