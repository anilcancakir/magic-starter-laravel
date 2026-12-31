# AI Model Settings

How staff choose the model, the fallback, the max tokens and the temperature of each AI task from the admin panel, while the code keeps the defaults and the list of models they may choose from.

- [Quick Reference](#quick-reference)
- [Introduction](#introduction)
- [Enabling](#enabling)
- [Configuration](#configuration)
- [Registering a Task](#registering-a-task)
- [Resolving Settings](#resolving-settings)
- [Recording the Settings on a Run](#recording-the-settings-on-a-run)
- [The Workbench](#the-workbench)
- [Versions](#versions)
- [When an Override Is Not Applied](#when-an-override-is-not-applied)
- [Failure Mode](#failure-mode)
- [Related Documentation](#related-documentation)

<a name="quick-reference"></a>
## Quick Reference

```php
$models->define(
    key: 'photo.estimate',
    label: 'Photo estimate',
    allowed: ['junior', 'quick'],
    defaults: new ModelSettings(model: 'junior', fallback: 'quick', maxTokens: 1500, temperature: null),
);

$settings = app(ResolvesModelSettings::class)->resolve('photo.estimate');
```

| Item | Value |
|:-----|:------|
| Feature | `Features::aiModels()`, then `php artisan magic-starter:install --features=ai-models` and `php artisan migrate`. |
| Register | `ModelRegistry::define()` in a service provider's `boot()`. |
| Resolve | `ResolvesModelSettings::resolve($key)` answers `model`, `fallback`, `maxTokens`, `temperature`, `source` and `hash`. |
| Bounds | Models from `allowed` only, max tokens from 1 to `ai_models.max_tokens_cap`, temperature from 0 to the task's `maxTemperature` (2 by default) or none. |
| History | Every save, restore and reset is a version with who and when. |
| Panel | `AiModelOverrideResource`, under the key `ai_models`. |

<a name="introduction"></a>
## Introduction

Model settings that live only in code need a deploy to move one task to a cheaper or a better model. With this feature staff change them in the admin panel, and the change applies from the next call.

The package never calls a model. Your code registers each task once, asks for its settings before every call, and makes the call itself. The model names are your own: whatever your gateway understands, such as an alias or a provider's model id.

**Feature:** `Features::aiModels()`. While it is off, `resolve()` answers the code defaults and never reads the database, so you can call it from the first day and switch the feature on later.

---

<a name="enabling"></a>
## Enabling

```php
// config/magic-starter.php
'features' => [
    Features::aiModels(),
],
```

Publish the two migrations, `create_ai_model_overrides_table.php` and `create_ai_model_settings_versions_table.php`, and run them:

```bash
php artisan magic-starter:install --features=ai-models
php artisan migrate
```

The settings are read through the application cache, so use a cache store every worker shares (Redis, database or file). A per-process `array` store would keep serving the old settings to the other workers after a save.

---

<a name="configuration"></a>
## Configuration

| Key | Default | Meaning |
|:----|:--------|:--------|
| `ai_models.max_tokens_cap` | `32768` | The highest max tokens any task may be given, by its code defaults or from the panel |

The cap holds for the code defaults too, and is checked with the feature off as well: a default above it throws when the application boots. Raise the cap before you register such a task. A published config without the key uses the default above.

---

<a name="registering-a-task"></a>
## Registering a Task

Register every task in a service provider's `boot()`, through `ModelRegistry::define()`:

```php
namespace App\Providers;

use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use Illuminate\Support\ServiceProvider;

class AiModelServiceProvider extends ServiceProvider
{
    public function boot(ModelRegistry $models): void
    {
        $models->define(
            key: 'photo.estimate',
            label: 'Photo estimate',
            allowed: array_keys(config('ai.models')),
            defaults: new ModelSettings(
                model: 'junior',
                fallback: 'quick',
                maxTokens: 1500,
                temperature: null,
            ),
        );
    }
}
```

| Argument | Purpose |
|:---------|:--------|
| `key` | Your own name for the task, unique even with letter case ignored, up to 100 characters; the one `resolve()` takes |
| `label` | What staff read in the panel |
| `allowed` | The model names staff may choose from, for the model and the fallback alike, up to 128 characters each |
| `defaults` | The settings the task is called with until staff change them |
| `maxTemperature` | The highest temperature the task takes, `2.0` when left out; `null` for a task that takes no temperature |

Take `allowed` from the list your gateway reads, as above, so a name the gateway does not know can never be saved.

`define()` throws an `InvalidArgumentException` for a key that is already defined or too long, for an allowed name that is blank or too long, for a `maxTemperature` that is not from 0 to 9.99 with at most two decimals, and for defaults staff could not save: a model or a fallback outside `allowed`, a fallback equal to the model, or a number outside its bounds. A mistake there fails the boot and your tests instead of a call in production.

### The Highest Temperature

Some providers refuse a temperature above 1, and some models take none at all. The bound belongs to the task, so set it to what every model in `allowed` takes:

```php
$models->define(
    key: 'incident.summary',
    label: 'Incident summary',
    allowed: ['reasoner'],
    defaults: new ModelSettings(model: 'reasoner', fallback: null, maxTokens: 4000),
    maxTemperature: null, // the model takes none; 1.0 for a provider that refuses more
);
```

With `null` the form shows no temperature field and a save stores none. With either bound, a save or a restore of a temperature the task does not take is refused, and an override stored before the bound was lowered is [not applied](#when-an-override-is-not-applied). The value is never lowered to the bound for you.

---

<a name="resolving-settings"></a>
## Resolving Settings

`AnilcanCakir\MagicStarter\Contracts\ResolvesModelSettings` has one method, `resolve(string $key): ResolvedModelSettings`:

| Property | Meaning |
|:---------|:--------|
| `model` | The model to call |
| `fallback` | The model to try when that one fails, or `null` for none; trying it is your code's work |
| `maxTokens` | The limit of the answer, in tokens |
| `temperature` | From 0 to the task's `maxTemperature`, or `null` to leave the provider's own; send no temperature then |
| `source` | `AiModelSettingsSource::CODE` or `AiModelSettingsSource::OVERRIDE` |
| `hash` | The sha256 of the four values |

`hash` covers the values and nothing else, so an override that equals the code defaults has their hash.

A key nobody registered throws an `InvalidArgumentException`; `ModelRegistry::find()` answers `null` instead, for a caller that has to ask first. Every `resolve()` is one read of the shared cache, with no memo inside the process, so a save in the panel reaches the next call on every worker, Octane and Horizon included. The cached map expires after 300 seconds as well, which bounds how long a write that bypasses the model can go unseen.

---

<a name="recording-the-settings-on-a-run"></a>
## Recording the Settings on a Run

Hand the hash to the [AI run log](ai-runs.md) as `settingsHash`:

```php
$settings = $this->models->resolve('photo.estimate');

$run = $this->runs->start(new AiRunStart(
    feature: 'photo.estimate',
    model: $settings->model,
    input: $description,
    settingsHash: $settings->hash,
));
```

The run's page shows the hash. The task's history in the workbench can be searched by it, which answers what the task was set to for that run, who set it and when.

The hash is stored in `ai_runs.settings_hash`, a column with a migration of its own, `add_settings_hash_to_ai_runs_table.php`. Until an application has run it, runs are recorded without the hash and one warning per process is logged with the reason `ai_runs_settings_hash_missing`.

---

<a name="the-workbench"></a>
## The Workbench

With the [admin panel](../basics/admin-panel.md) installed and the feature on, the plugin adds `AiModelOverrideResource` behind the panel's own access gate. `MagicStarterPlugin::make()->withoutResources(['ai_models'])` drops it like any other.

- **Change a task's settings** opens the form on a registered task that nobody has changed yet, filled with its code defaults. The selects offer the task's `allowed` models only.
- A task's page shows the stored values, the settings in force with their hash, and the code defaults.
- **Reset to the code defaults** clears the stored values. The task's row and its history stay.

The list badges each task:

| Badge | Meaning |
|:------|:--------|
| Applied | The next call uses the stored settings |
| Code defaults | Staff reset the task |
| Not applied | The registration no longer accepts a stored value, so the code defaults answer; the page names the reason |
| Orphaned | The host no longer registers the task, so nothing applies its settings |

A task's key, including its case, must not change once staff have saved settings for it: the stored settings stay under the old key.

The writes go through three contracts, `SavesAiModelSettings`, `RestoresAiModelSettings` and `ResetsAiModelSettings`, which you can swap like any other [action contract](../architecture/action-contracts.md). The default save and restore refuse a value the task does not accept with a `ValidationException` on its field.

Two people can have the same task open. When one of them saves, restores or resets it, the other's save is refused with a message to reload the page, so an old form never undoes a newer change. The form does this by sending `loaded_version`, the number of the latest version it opened on (0 for a task without one). It is an optional key of the save's input: a caller that leaves it out overwrites whatever is stored.

---

<a name="versions"></a>
## Versions

Every save, restore and reset writes a row to `ai_model_settings_versions` in the transaction of the change itself: the values, their hash, the staff user and the time. Versions are numbered from 1 within a task, and nothing rewrites or prunes them. Deleting the staff user clears the name and keeps the version.

**Restore** on an earlier version puts its values in force again and writes that as a new version. The registration is checked again, so a version whose model has left `allowed` is refused. Restoring a version that was a reset returns the task to its code defaults.

---

<a name="when-an-override-is-not-applied"></a>
## When an Override Is Not Applied

An override is applied whole or not at all. The code defaults answer, all four of them, once one stored value is no longer accepted:

- the model or the fallback left `allowed`
- the max tokens are above a cap that was lowered since
- the temperature is above a `maxTemperature` that was lowered since, or the task takes none now

Nothing is deleted. The task reads "Not applied" until someone saves accepted values, and the stored settings apply again by themselves if the registration accepts them again.

While it lasts, `resolve()` logs one warning a day for the stored settings, counted in the shared cache over all processes: reason `ai_model_override_ignored`, with the task's `key` and the `refusals`, such as `temperature_out_of_range`. Changed settings that are still refused log a new line. A cache that cannot store the count logs nothing, and the panel's badge still shows the state. The same holds inside a transaction on the connection of a `database` cache, where a failed write could break your transaction.

A changed code default does not touch an override: staff chose the values, and they stay in force.

---

<a name="failure-mode"></a>
## Failure Mode

Settings must not stop a model call. When the database cannot answer, `resolve()` answers the code defaults, and the first failure in a process logs one warning with the reason `ai_model_overrides_unreadable`. A missing table (an upgrade that has not migrated yet), a lost connection and a database-backed cache store are all covered. A failure of any other cache store propagates.

A failed read is not cached, so the next call reads the database again. The read runs in its own transaction, a savepoint inside yours, so on PostgreSQL a failed read does not abort a transaction your code has open.

<a name="related-documentation"></a>
## Related Documentation

- [AI Tasks](./ai-tasks.md): the task's page that joins this with its other parts.
- [AI Run Log](./ai-runs.md): recording each call with its settings hash.
- [AI Prompt Overrides](./ai-prompts.md): tuning the prompt of a task the same way.
- [Admin Panel](../basics/admin-panel.md): the panel that hosts the workbench.
- [Action Contracts](../architecture/action-contracts.md): swapping the save, restore and reset actions.
