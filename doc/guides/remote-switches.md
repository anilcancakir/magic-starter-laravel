# Remote Switches

How staff turn a capability off from the admin panel without a deploy, for everyone or for chosen platforms and builds, while the server refuses its routes.

- [Quick Reference](#quick-reference)
- [Introduction](#introduction)
- [Enabling](#enabling)
- [Registering a Switch](#registering-a-switch)
- [Guarding a Route](#guarding-a-route)
- [Asking in Code](#asking-in-code)
- [The Client Headers](#the-client-headers)
- [What the Client Reads](#what-the-client-reads)
- [The Panel](#the-panel)
- [History](#history)
- [Failure Mode](#failure-mode)
- [Gotchas](#gotchas)
- [Related Documentation](#related-documentation)

<a name="quick-reference"></a>
## Quick Reference

```php
$switches->define(key: 'photo_upload', label: 'Photo upload', failClosed: true);

Route::post('photos', StorePhotoController::class)->middleware('remote-switch:photo_upload');
```

| Item | Value |
|:-----|:------|
| Feature | `Features::remoteSwitches()`, then `php artisan magic-starter:install --features=remote-switches` and `php artisan migrate`. |
| Register | `RemoteSwitchRegistry::define()` in a service provider's `boot()`. |
| Enforce | The route middleware `remote-switch:<key>`, or `remote-switch:<key>,<key>` for several: a 503 while one is off for the caller. |
| Ask | `RemoteSwitches::isOn($key, $client)`. |
| Client headers | `X-Client-Platform` (`ios`, `android`, `web`) and `X-Client-Build` (a whole number from 1 to 2147483647). |
| Client list | `switches` in `GET settings`, or `RemoteSwitches::offFor($client)` in an endpoint of your own. |
| Panel | `RemoteSwitchResource`, under the key `remote_switches`. |
| Write | The `UpdatesRemoteSwitches` contract. |

<a name="introduction"></a>
## Introduction

A camera feature misbehaves, or the provider behind a paid lookup is down, and it has to stop now. Hiding a button does not do that: a build that is already installed still calls the route. A remote switch is enforced on the server, so it holds for every build.

You register the capabilities staff may turn off. Staff turn one off in the panel, for all clients or for chosen platforms and builds, with an optional reason for the person. A guarded route then answers 503, and `GET settings` lists the switch so the app can hide the entry point. Every change is kept with who made it.

A switch nobody has touched is on.

---

<a name="enabling"></a>
## Enabling

```php
// config/magic-starter.php
'features' => [
    Features::remoteSwitches(),
],
```

Publish the two migrations, `create_remote_switches_table.php` and `create_remote_switch_changes_table.php`, and run them:

```bash
php artisan magic-starter:install --features=remote-switches
php artisan migrate
```

While the feature is off there is no middleware alias, no `switches` key in `GET settings` and no panel resource, every switch is on, and nothing is read. Registering switches is harmless then. A route that names the `remote-switch` alias is not: Laravel cannot resolve the name and the route fails, rather than run unguarded. For a route that has to work with the feature on and off, name the class:

```php
use AnilcanCakir\MagicStarter\Http\Middleware\EnforceRemoteSwitch;

Route::post('photos', StorePhotoController::class)->middleware(EnforceRemoteSwitch::class . ':photo_upload');
```

The switches are read through the application cache, so use a store every worker shares: Redis or database, or `file` when everything runs on one server. With a store that is not shared, such as `file` on several servers or `array`, the other workers keep the old state for up to 60 seconds after a save.

---

<a name="registering-a-switch"></a>
## Registering a Switch

Register every switch in a service provider's `boot()`:

```php
namespace App\Providers;

use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use App\Enums\Capability;
use Illuminate\Support\ServiceProvider;

class RemoteSwitchServiceProvider extends ServiceProvider
{
    public function boot(RemoteSwitchRegistry $switches): void
    {
        $switches->define(key: Capability::PhotoUpload->value, label: 'Photo upload', failClosed: true);
        $switches->define(key: Capability::Comments->value, label: 'Comments', failClosed: false);
    }
}
```

| Argument | Purpose |
|:---------|:--------|
| `key` | Your own name for the capability, unique, up to 100 characters, without a comma |
| `label` | What staff read in the panel |
| `failClosed` | What a [failed read](#failure-mode) answers for this switch: `true` means off |

`define()` throws an `InvalidArgumentException` for a blank, too long or repeated key, or one with a comma, which separates middleware parameters. A mistake fails the boot and your tests.

---

<a name="guarding-a-route"></a>
## Guarding a Route

A switch belongs on routes that start new work, never on reading or deleting one's own data, consent, account deletion or sign-in, because switching those off takes away something a person is entitled to.

`remote-switch:<key>` refuses the request while the switch is off for the caller:

```json
{
    "code": "feature_switched_off",
    "switch": "photo_upload",
    "message": "Photo upload is back in an hour."
}
```

The status is 503. No `Retry-After` header is sent, because nobody knows when staff turn the switch on again.

A route that needs several capabilities names them all, `remote-switch:photo_upload,comments`, and `switch` is the first one in that order that is off.

`message` is the reason in the application's current locale, else in `magic-starter.defaults.locale`, else `null`. Place your locale middleware before this one. A route that names a key nobody registered throws an `InvalidArgumentException`.

---

<a name="asking-in-code"></a>
## Asking in Code

`AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitches` answers the same question where a route is too coarse:

```php
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\ClientContext;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitches;

public function __construct(
    private readonly RemoteSwitches $switches,
) {}

public function store(Request $request): JsonResponse
{
    if ($this->switches->isOn('photo_upload', ClientContext::fromRequest($request))) {
        // ...
    }
}
```

| Method | Answers |
|:-------|:--------|
| `isOn($key, $client)` | `bool` |
| `off($key, $client)` | A `SwitchedOff` with `key` and `message`, or `null` while the switch is on |
| `offFor($client)` | A list of `{key, message}`, one for every switch that is off, in definition order |

Pass `null` as the client in a job or a command: only the all-clients rule applies then. A key nobody registered throws.

---

<a name="the-client-headers"></a>
## The Client Headers

| Header | Accepted value |
|:-------|:---------------|
| `X-Client-Platform` | `ios`, `android` or `web`, in lowercase |
| `X-Client-Build` | Digits only, from 1 to 2147483647, without a leading zero |

An unknown or malformed value counts as a header that was not sent, and so does a header sent more than once.

| Staff turned it off for | Off for the caller when |
|:------------------------|:------------------------|
| Everyone | Always, whatever the headers say |
| Chosen platforms | `X-Client-Platform` names one of them |
| Chosen platforms and a build range | `X-Client-Platform` names one of them and `X-Client-Build` is inside the range, both ends included |

> [!WARNING]
> A switch limited to a platform or a build range is a rollout tool, not a security boundary: a caller can send any header, or none. To stop a capability for certain, turn it off for everyone.

An app that sends no headers, such as a build older than this feature, is reached by the all-clients rule only. A cross-origin web client sends two custom headers, so list both in `allowed_headers` in `config/cors.php`.

---

<a name="what-the-client-reads"></a>
## What the Client Reads

`GET settings` gains `switches` while the feature is on: the switches that are off for the caller, judged by the same headers. The list is empty while everything is on.

```json
{
    "switches": [
        { "key": "photo_upload", "message": "Photo upload is back in an hour." },
        { "key": "comments", "message": null }
    ]
}
```

The body now differs per caller, so the response carries `Cache-Control: no-store, private` and a `Vary` header that names both client headers and `Accept-Language`. Do not put a shared cache in front of it that ignores them.

`message` is in the application's current locale. This is a package route, so add your locale middleware to `magic-starter.route_middleware`; without it every caller gets the reason in the application's default locale.

An app that serves its own config endpoint calls the same method. `message` is in the application's current locale, and the response must not be shared between callers:

```php
public function show(Request $request, RemoteSwitches $switches): JsonResponse
{
    return response()
        ->json(['switches' => $switches->offFor(ClientContext::fromRequest($request))])
        ->withHeaders(['Cache-Control' => 'no-store, private']);
}
```

---

<a name="the-panel"></a>
## The Panel

With the [admin panel](../basics/admin-panel.md) installed, the plugin adds `RemoteSwitchResource` under Operations, behind the panel's own access gate. `MagicStarterPlugin::make()->withoutResources(['remote_switches'])` drops it.

- "Turn a switch off" lists every registered switch that is on. Choose who it is off for, and write the reason in the locales you support.
- The list shows each switch staff have changed, with its state. Open one to change its rule or to set it to "On", which clears the rule and the reason.
- Filter the list by status: on, off for everyone, off for chosen platforms or orphaned. A row counts under one status only, the one its status column shows.
- Select one or more switches and press "Turn on" or "Turn off". The modal names those that will change; turning off drops a platform or build range and the reason, turning on clears both. Every change goes through the contract with its history row, and a switch already in that state is left alone. If one is refused, it is named and none of them changes.
- A switch nobody has changed has no row, so "select all" does not reach it. Turn it off with "Turn a switch off".
- A row whose key you no longer register is **orphaned**. It is listed, never applied, and cannot be changed or selected. Its state applies again if you register the key again.
- A save is refused when someone else changed the switch after the page or the confirmation was opened, so nobody undoes a change they have not seen.

Both pages write through `UpdatesRemoteSwitches`, which you can swap like any other [action contract](../architecture/action-contracts.md). The default refuses an unregistered key, a platform rule without a platform, and platforms or builds on any other state. The contract does not check that the actor is staff, since the panel does, so authorise first if you call it from a route of your own.

An editor of your own that shows the rule first sends `$switch->rule()->hash()` back as `loaded_rule_hash` and gets the same refusal of a stale save. Without the key the save always applies.

---

<a name="history"></a>
## History

Each change writes a row to `remote_switch_changes` in the same transaction: the key, `changed_by`, `created_at`, `old_state` and `new_state`. If the history cannot be written, the change is not made either. Saving a switch without changing it writes nothing.

The History tab of a switch shows its rows. Deleting a staff account clears `changed_by` and keeps the row.

---

<a name="failure-mode"></a>
## Failure Mode

When the switches cannot be read (a missing table, a lost connection, a cache store that is down), each switch answers the `failClosed` it was registered with: `true` is off, with a `null` message, and `false` is on. The first failure in a process logs one warning with the reason `remote_switches_unreadable`. A failed read is not cached, so the next request tries again.

One row that cannot be judged, such as a state written by hand that the package does not know, answers its own `failClosed` and leaves the other switches alone.

Choose `true` where running unguarded is worse than being unavailable, such as a paid provider call, and `false` where the capability matters more than the switch, such as posting a comment.

A save reaches the next request on every worker that shares the cache store; a `file` store is shared on one server only. The cached map also expires after 60 seconds, which bounds a write that bypasses the model or a reader that cached the old rows just as a change was committed.

While your code has a database transaction open, the rows are read directly and the cache is left alone.

<a name="gotchas"></a>
## Gotchas

| Mistake | Fix |
|:--------|:----|
| Limiting a switch to a platform to block an abuser | A header is the caller's own word. Turn the switch off for everyone. |
| Hiding the button and leaving the route unguarded | Put `remote-switch:<key>` on the route; `switches` only tells the app what to hide. |
| Turning the feature off while routes name the alias | Remove the alias from the routes first, or name `EnforceRemoteSwitch::class`. |
| Deploying with `failClosed: true` before migrating | A missing table is a failed read, so the capability is off until the migration ran. |
| Expecting a build range to reach a build without headers | Only the all-clients rule applies to it. |

<a name="related-documentation"></a>
## Related Documentation

- [Admin Panel](../basics/admin-panel.md): the panel that hosts the resource, and who can enter it.
- [Profile](../basics/profile.md#settings-api): the settings endpoint that carries `switches`.
- [Action Contracts](../architecture/action-contracts.md): swapping the update action.
- [Configuration](../getting-started/configuration.md): the `remote-switches` feature toggle.
