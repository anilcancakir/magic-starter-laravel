# Remote Switches

## Where to Find It

- Registry and resolver: `src/Support/RemoteSwitches/RemoteSwitchRegistry.php`, `RemoteSwitches.php`, `ClientContext.php`
- Middleware: `src/Http/Middleware/EnforceRemoteSwitch.php`, alias `remote-switch`
- Write path: `src/Contracts/UpdatesRemoteSwitches.php`, `src/Actions/UpdateRemoteSwitch.php`
- Tables: `remote_switches` (one row per switch staff changed), `remote_switch_changes` (history)
- Panel: `src/Filament/Resources/RemoteSwitches/`, plugin key `remote_switches`

## Enable It

`php artisan magic-starter:install --features=remote-switches`, then `php artisan migrate`. While the feature is off the alias, the `switches` key in `GET settings` and the panel resource do not exist, and every switch is on.

## Add a Switch

1. Register it in a service provider's `boot()`. The key is up to 100 characters without a comma; use a backed enum value.

```php
public function boot(RemoteSwitchRegistry $switches): void
{
    $switches->define(key: Capability::PhotoUpload->value, label: 'Photo upload', failClosed: true);
}
```

2. Guard the route, after the locale middleware: `->middleware('remote-switch:photo_upload')`, or several keys separated by commas. Off for the caller, it answers 503 with `code` `feature_switched_off`, `switch` (the first one that is off) and `message` (null without a reason).
3. Where a route is too coarse, ask `app(RemoteSwitches::class)->isOn($key, ClientContext::fromRequest($request))`; pass `null` in a job. `offFor($client)` answers the `{key, message}` list `GET settings` sends, for a config endpoint of the app's own; send it `no-store`.
4. Test it by creating a `RemoteSwitch` row with `state` `RemoteSwitchState::OFF` and asserting the 503.

## What to Watch For

- Guard routes that start new work, never reading or deleting one's own data, consent, account deletion or sign-in.
- `failClosed` is what a failed read answers: `true` means off. A missing table is a failed read, so migrate before you deploy a guarded route.
- `X-Client-Platform` (`ios`, `android`, `web`) and `X-Client-Build` (1 to 2147483647) are untrusted. Never use a platform or build rule to keep someone out; only a switch that is off for everyone holds for every caller.
- Both `RemoteSwitches` and the middleware throw `InvalidArgumentException` for a key nobody registered.
- `GET settings` writes the reason in the current locale, so the app's locale middleware belongs in `magic-starter.route_middleware`.
- Turning the feature off breaks a route that names the alias. Remove the alias first, or name `EnforceRemoteSwitch::class . ':<key>'`.
- Change a switch through `UpdatesRemoteSwitches`, never `$switch->update()`, which leaves no history. The contract does not check that the actor is staff: the panel does, any other caller must. An editor sends the `$switch->rule()->hash()` it opened as `loaded_rule_hash`, and a stale save is refused.
