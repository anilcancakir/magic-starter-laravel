# Notification Preferences

## Where to Find It

- `src/NotificationPreferenceRegistry.php`: type registration, channel aliases, slug resolution
- `src/Traits/HasNotifications.php`: `prefers()`, `notificationPreferenceMatrix()`, OneSignal routing
- `src/Listeners/GateNotificationChannels.php`: the `NotificationSending` listener that gates channels
- `src/Models/NotificationSetting.php`: a notifiable's per-type, per-channel override
- `config/magic-starter.php`: the `notifications` feature flag

## What to Watch For

### The registry defines types and channels

- Register types from a service provider's `boot()`: `NotificationPreferenceRegistry::register([OrderShipped::class => ['label' => '...', 'channels' => ['mail', 'push'], 'default' => ['mail'], 'locked' => []]])`. The key is the notification class. Name mail `mail`, the channel Laravel reports on `NotificationSending`: there is no built-in alias from `email`, and a channel the type does not list is delivered whatever the user chose.
- `label` goes through `__()` when the matrix is built, so a multi-language app registers a translation key rather than a sentence. Register the key, not `__('...')` itself: `boot()` runs before any locale middleware, and under Octane once per worker, so a `__()` there freezes the first request's language for every later one. A finished sentence still works, since `__()` returns a string it has no line for unchanged.
- `NotificationPreferenceRegistry::channelAliases(['push' => 'onesignal'])` maps a logical name to a driver channel name, the name the channel was registered under, not its class. With the `onesignal` feature on, the package registers the `onesignal` and `onesignal-sms` drivers and the aliases `push` and `sms` for them itself.
- A slug is derived from the class basename with the `Notification` suffix stripped, in snake case; a `slug` key in the registration overrides it.

### `GateNotificationChannels` runs on every `NotificationSending`

- An unregistered notification class is delivered.
- A notifiable without `prefers()` is delivered.
- `resolveLogicalChannel()` maps the driver channel back to its logical name, so an aliased channel is gated under its alias. A `broadcast` the type does not register answers to its `database` preference, since it is the live copy of that row.
- A channel the type does not list in `channels` is delivered.
- A locked channel is always delivered, whatever the user chose.
- A notification implementing `Contracts\BypassesNotificationPreferences` is asked `bypassesPreference($notifiable, $logicalChannel)` after the locked check and before `prefers()`; true delivers despite a disabled preference.
- Otherwise the listener returns `prefers()`, and false cancels that channel.

### `prefers()` falls back in three steps

1. A type that is not registered returns true.
2. A `NotificationSetting` row for the type and channel returns its `is_enabled`.
3. Otherwise the channel is enabled when it is in the registered `default` list.

### `notificationPreferenceMatrix()` builds the settings payload

- It returns type slug to `label` plus `channels`, each channel carrying `enabled` and `locked`.
- `enabled` follows a stored override and falls back to the registry default.
- A locked channel cannot be toggled, so the client shows it disabled; `NotificationPreferenceRegistry::locked()` lists them per type.

### A push goes to the registered devices

- `AnilcanCakir\MagicStarter\Notifications\Channels\OneSignalChannel` sends a push to a user to `PushDevice::subscriptionIdsFor($user)`: the `push_devices` rows that are `on`, carry a subscription id and carry the user's own external id. No such row means no call to OneSignal; a warning is logged hourly while nothing in the application registers. It never adds the account's alias.
- The client registers its device through `POST devices/push-state` (needs `notifications` and `onesignal`), so the app sets `notifications.push_state.report_path` and `release_path` and calls `Notify.pushState.watch()` in a provider's `boot()`. Do not work around a missing row by setting `include_aliases` in the notification: that skips the check for a live session.
- A row belongs to the access token of its report (`personal_access_token_id`) and is deleted with it, by a foreign key: sign-out, an ended session, a revoked or pruned token. It counts only while the token signs in (`Support\TokenLife::isLive()`: `expires_at`, `sanctum.expiration`, the idle limit). A row without a token (from before the column, or from a cookie session) counts for `onesignal.untied_device_days` (30) after its last report.
- A payload that sets a target itself (`include_aliases`, `include_subscription_ids`, `included_segments`, `filters`, or an email, phone or token list) is sent as it is, because OneSignal takes one targeting method per message.
- `routeNotificationForOneSignal()` returns `['external_id' => [MagicStarter::onesignalExternalIdPrefix() . $this->getKey()]]`. It is the alias a device has to be subscribed under to count, and the target of a payload whose `target_channel` is not `push` (SMS). A notifiable that is not the user model is addressed through it on push too, and is refused with an `InvalidArgumentException` without it.
- The prefix (`magic-starter.onesignal.external_id_prefix`, default `user_`) exists because OneSignal rejects a bare numeric external id, and it has to match the client's `Notify.initializePush(prefix + user.id)`; a device reported under another id gets a 422 and no push.

### Consumer pattern

List `Features::notifications()` in `magic-starter.features` first: without it `GateNotificationChannels` is not registered, so preferences are ignored, and the `notifications` and `notification-preferences` routes do not exist. Then write ordinary Laravel notifications, register each type with its channels in the registry, and let `GateNotificationChannels` filter delivery. The settings screen reads `notificationPreferenceMatrix()` through `GET notification-preferences` and writes through `PUT notification-preferences`.
