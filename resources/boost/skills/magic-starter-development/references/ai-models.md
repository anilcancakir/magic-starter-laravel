# AI Model Settings

## Where to Find It

- Registration and resolving: `src/Support/AiModels/` (`ModelRegistry`, `ModelSettings`, `ModelDefinition`, `ResolvedModelSettings`), contract `ResolvesModelSettings`
- Writes: contracts `SavesAiModelSettings`, `RestoresAiModelSettings`, `ResetsAiModelSettings` and the actions of the same stem, all through `ModelSettingsWriter`
- Models: `AiModelOverride` (one row per task), `AiModelSettingsVersion` (one row per change)
- Panel: `src/Filament/Resources/AiModels/`, plugin key `ai_models`
- Config: `magic-starter.ai_models.max_tokens_cap`
- Guide: `doc/guides/ai-models.md`

## Register, Resolve, Record

The package never calls a model. Register each task in a provider's `boot()`, resolve before each call, and hand the hash to the run log:

```php
use AnilcanCakir\MagicStarter\Contracts\RecordsAiRuns;
use AnilcanCakir\MagicStarter\Contracts\ResolvesModelSettings;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunStart;

public function boot(ModelRegistry $models): void
{
    $models->define(
        key: 'photo.estimate',
        label: 'Photo estimate',
        allowed: ['junior', 'quick'],
        defaults: new ModelSettings(model: 'junior', fallback: 'quick', maxTokens: 1500, temperature: null),
    );
}

$settings = app(ResolvesModelSettings::class)->resolve('photo.estimate');
$run = app(RecordsAiRuns::class)->start(new AiRunStart(
    feature: 'photo.estimate',
    model: $settings->model,
    settingsHash: $settings->hash,
));
```

## What to Watch For

- `resolve()` needs neither the feature nor the tables: without `Features::aiModels()` it answers the code defaults and reads nothing. An unregistered key throws.
- Take `allowed` from the list the gateway reads, so an unknown name can never be saved. The fallback comes from the same list, may be null and may not equal the model.
- `define()` throws at boot for defaults staff could not save, a `maxTokens` above `ai_models.max_tokens_cap` (32768) included, whether the feature is on or off.
- `define()` takes an optional `maxTemperature` (default `2.0`): the highest temperature every model in `allowed` takes. Pass `1.0` for a provider that refuses more, `null` for a model that takes none, which hides the field and stores none. A value above it is refused on a save or a restore, never lowered.
- An override applies whole or not at all. Once its model or fallback leaves `allowed`, its max tokens exceed a lowered cap or its temperature a lowered `maxTemperature`, the code defaults answer, the panel badges it "Not applied" and one warning a day is logged with the reason `ai_model_override_ignored`.
- Never write `AiModelOverride` directly: a save, a restore and a reset each write a version in the same transaction, and a direct write leaves the history without it. A replacement action calls `ModelSettingsGuard::ensureAccepted()` and `ModelSettingsWriter::write()`.
- A screen of the host's own that edits settings passes `loaded_version` to the save, the number of the latest version it loaded (0 for none), so a stale form is refused. Without it the save overwrites.
- Two task keys may not differ only by letter case.
- `fallback` is a value, not behaviour: trying it after a failure is the host's code.
- `ai_runs.settings_hash` has its own migration, `add_settings_hash_to_ai_runs_table`. Without it runs are still recorded, without the hash.
- The settings are cached, so the workers need a shared cache store.
