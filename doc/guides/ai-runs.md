# AI Run Log

A record of every model call your application makes, one run per logical call and one attempt per provider leg, with the usage and cost each reported.

- [Quick Reference](#quick-reference)
- [Introduction](#introduction)
- [Enabling](#enabling)
- [Configuration](#configuration)
- [Recording a Run](#recording-a-run)
- [Recording a Cache Hit](#recording-a-cache-hit)
- [Pictures](#pictures)
- [Tokens and Cost](#tokens-and-cost)
- [Masking](#masking)
- [Personal Texts](#personal-texts)
- [Pruning](#pruning)
- [Admin Panel](#admin-panel)
- [Related Documentation](#related-documentation)

<a name="quick-reference"></a>
## Quick Reference

| Item | Value |
|:-----|:------|
| Feature | `Features::aiRuns()`, then `php artisan magic-starter:install --features=ai-runs` and `php artisan migrate`. |
| Contract | `AnilcanCakir\MagicStarter\Contracts\RecordsAiRuns`; your code makes the call and hands it plain values. |
| Personal texts | `MagicStarter::keepAiRunTextsUsing()` says, by feature, whose texts are stored; all of them without it. |
| Pictures | `ai_runs.pictures.disk` names a private disk; off while it is null, the default. |
| Retention | `ai_runs.retention_days`, 30 by default; the prune blanks bodies and keeps the metadata. |
| Abandoned | `ai_runs.abandon_after_minutes`, 30 by default, closes a run that lost its caller. |
| Prune | `php artisan magic-starter:ai-runs:prune`, hourly while the feature is on. |
| Panel | `AiRunResource` and `AiRunStatsWidget`, under the key `ai_runs`. |

<a name="introduction"></a>
## Introduction

The AI run log records every model call your application makes: one run per logical call, one attempt per provider leg (a retry or a fallback is its own attempt), with the usage and cost each reported and, until the prune blanks them, the prompt and the answer. It answers "what did this feature spend, and why did it fail" after the request is gone.

The package never calls a model and has no `laravel/ai` dependency. Your code makes the call and hands the log plain values through one contract, `AnilcanCakir\MagicStarter\Contracts\RecordsAiRuns`.

**Feature:** `Features::aiRuns()`. While it is off, `start()` answers `null`, nothing is written, and no prune, panel resource or widget exists.

---

<a name="enabling"></a>
## Enabling

```php
// config/magic-starter.php
'features' => [
    Features::aiRuns(),
],
```

Publish the migrations, `create_ai_runs_table.php`, `create_ai_run_attempts_table.php`, `add_settings_hash_to_ai_runs_table.php`, `add_started_by_to_ai_runs_table.php` and `add_pictures_to_ai_runs_table.php`, and run them in that order:

```bash
php artisan magic-starter:install --features=ai-runs
php artisan migrate
```

The installer stamps the runs table first because the attempts table references it. A host that upgrades without migrating loses nothing: the recorder skips a missing table, records runs without the settings hash or the pictures while a column is missing, and logs one warning per process for each.

---

<a name="configuration"></a>
## Configuration

| Key | Default | Meaning |
|-----|---------|---------|
| `ai_runs.retention_days` | `30` | Days a run and its attempts keep their bodies before the prune blanks them; at least 1 |
| `ai_runs.abandon_after_minutes` | `30` | Minutes after which a run still `running` is closed as `abandoned`; at least 1 |
| `ai_runs.max_body_bytes` | `262144` | Bytes one stored string may hold; the rest is cut |
| `ai_runs.pictures.disk` | `null` | A disk of `config/filesystems.php` for the [pictures](#pictures) of a run; null drops them |
| `ai_runs.pictures.max_bytes` | `5242880` | Bytes one picture may hold; a larger one is dropped |
| `ai_runs.pictures.max_count` | `8` | Pictures of one run on one side, input or output; the rest are dropped |
| `ai_runs.mask.extra_patterns` | `[]` | Your own regular expressions, applied after the built-in ones |
| `ai_runs.mask.extra_keys` | `[]` | Your own key names, masked like the built-in ones |

Every key is optional. The package merges its config shallowly, so a published `ai_runs` block replaces the package one whole, and the numbers fall back to the defaults above when the block leaves them out. The masking defaults are not config at all: they live in `SecretMasker` and always apply, so a published block can add to them but never switch them off.

---

<a name="recording-a-run"></a>
## Recording a Run

`RecordsAiRuns` has three methods, called in this order around one model call:

| Method | Purpose |
|--------|---------|
| `start(AiRunStart $start): int\|string\|null` | Opens a `running` run and answers its key |
| `attempt(int\|string\|null $run, AiRunAttemptData $attempt): void` | Records one finished provider call; `attempt` counts from 1 and is unique within the run |
| `finish(int\|string\|null $run, AiRunOutcome $outcome): void` | Closes the run and folds provider, model, usage and cost from its attempts |

```php
namespace App\Services;

use AnilcanCakir\MagicStarter\Contracts\RecordsAiRuns;
use AnilcanCakir\MagicStarter\Enums\AiCostSource;
use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunAttemptData;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunOutcome;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunStart;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiUsage;
use Throwable;

class IncidentAnalyst
{
    // ModelGateway and the answer it returns are your own; the package never sees a model.
    public function __construct(
        private readonly RecordsAiRuns $runs,
        private readonly ModelGateway $gateway,
    ) {}

    public function analyse(Incident $incident, string $instructions, string $question): string
    {
        $began = hrtime(true);

        // Open the run before the call, so a crash leaves a `running` row for the prune to close.
        $run = $this->runs->start(new AiRunStart(
            feature: 'incident.analysis',
            teamId: $incident->team_id,
            subjectType: $incident->getMorphClass(),
            subjectId: $incident->getKey(),
            promptHash: hash('sha256', $instructions),
            model: 'claude-sonnet-4-5',
            instructions: $instructions,
            input: $question,
        ));

        try {
            $answer = $this->gateway->ask($instructions, $question);
        } catch (Throwable $exception) {
            $this->runs->attempt($run, new AiRunAttemptData(
                attempt: 1,
                provider: 'anthropic',
                model: 'claude-sonnet-4-5',
                status: AiRunStatus::FAILED,
                errorClass: $exception::class,
                errorMessage: $exception->getMessage(),
            ));
            $this->runs->finish($run, new AiRunOutcome(
                status: AiRunStatus::FAILED,
                errorClass: $exception::class,
                errorMessage: $exception->getMessage(),
                durationMs: $this->elapsedMs($began),
            ));

            throw $exception;
        }

        $this->runs->attempt($run, new AiRunAttemptData(
            attempt: 1,
            provider: 'anthropic',
            model: $answer->model,
            status: AiRunStatus::SUCCEEDED,
            finishReason: $answer->finishReason,
            usage: new AiUsage(
                inputTokens: $answer->inputTokens,
                outputTokens: $answer->outputTokens,
                cacheReadTokens: $answer->cacheReadTokens,
                cacheWriteTokens: $answer->cacheWriteTokens,
            ),
            costUsd: $answer->costUsd,
            costSource: AiCostSource::PROVIDER,
        ));
        $this->runs->finish($run, new AiRunOutcome(
            status: AiRunStatus::SUCCEEDED,
            output: $answer->text,
            durationMs: $this->elapsedMs($began),
        ));

        return $answer->text;
    }

    private function elapsedMs(int $began): int
    {
        return (int) ((hrtime(true) - $began) / 1_000_000);
    }
}
```

The run is opened as `running`, and `finish()` writes the status you pass: `succeeded` or `failed`. `AiRunOutcome` and `AiRunAttemptData` accept only those two and throw an `InvalidArgumentException` for any other status.

The host never branches on the recorder. A `null` run key (feature off, table missing, or a failed write) makes `attempt()` and `finish()` no-ops, so the three calls stay the same. The recorder never throws into your call path:

- Every value is made storable before it is written. Invalid UTF-8 is scrubbed and NUL bytes are stripped from every string, `NAN` and `INF` become `null`, an object becomes the array its JSON form decodes to, and `feature`, `provider`, `model`, `finishReason`, `errorClass` and the other names are cut to the width of their column.
- Every write builds its row and runs in its own savepoint, so a failed log row cannot roll back your transaction on PostgreSQL. A `QueryException`, a `JsonEncodingException` or a `DeadlockException` loses that one row and is logged at error level; a missing table is skipped with one warning. Anything else is a bug and propagates.
- The one failure that does throw is configuration: an `extra_patterns` entry that does not compile stops the application from booting, with a message naming the pattern, instead of failing every recorded call.

`AiRunStart` also takes `source` (`AiPromptSource::CODE` unless an [override](ai-prompts.md) supplied the prompt, then `AiPromptSource::OVERRIDE`; the package itself writes `AiPromptSource::PREVIEW` for a [body staff tested](ai-prompts.md#testing-an-unsaved-body)), `context` (named blocks sent with the prompt) and `tools` (the tool names offered). An attempt takes `toolCalls`, a list of `name`, `arguments` and `result`.

`settingsHash` is the `hash` of the [model settings](ai-models.md#recording-the-settings-on-a-run) the call was made with, stored in `settings_hash` beside `prompt_hash`.

`startedBy` is the key of the staff member who started the work by hand, stored in `started_by` and shown on the run's page; an [AI task](ai-tasks.md) hands it to its `run`.

The `ai_runs` table also holds a `cache_hit` status and a `source_run_id` column for a run that reused another run's answer. [`hit()`](#recording-a-cache-hit) writes them.

---

<a name="recording-a-cache-hit"></a>
## Recording a Cache Hit

When your own response cache answers a call, record that nothing was spent with `hit()`:

```php
public function hit(AiRunStart $start, int|string $sourceRunId): int|string|null
```

```php
$cached = $this->answers->find($hash);

if ($cached !== null) {
    $this->runs->hit(new AiRunStart(
        feature: 'incident.analysis',
        teamId: $incident->team_id,
        promptHash: $hash,
    ), sourceRunId: $cached->run_id);

    return $cached->text;
}
```

`$sourceRunId` is the key of the run that produced the answer you served; keep it next to the cached answer when you store it. The row is written already closed: status `cache_hit`, `source_run_id` set, every token count `0`, `cost_usd` `0`, no cost source, and a zero duration. It has no attempts, so there is nothing to `attempt()` or `finish()`.

`hit()` answers the new run's key, or `null` when the feature is off, the table is missing or the write failed, and it never throws, on the same terms as `start()`. A custom `RecordsAiRuns` implementation has to provide it.

---

<a name="pictures"></a>
## Pictures

Hand the recorder the pictures you sent to a model and those it made, and staff see them on the run's page. It is off until you name a disk:

```php
// config/magic-starter.php
'ai_runs' => [
    'pictures' => [
        'disk' => 'local',
    ],
],
```

Use a private disk. The package serves the files itself and never gives a public or signed URL, but it cannot close a disk that is already open to the web.

```php
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunPicture;

$run = $this->runs->start(new AiRunStart(
    feature: 'meal.scan',
    pictures: [
        new AiRunPicture($bytes, 'image/jpeg', label: 'Photo', keepFor: 24),
    ],
));

$this->runs->finish($run, new AiRunOutcome(
    status: AiRunStatus::SUCCEEDED,
    pictures: [
        new AiRunPicture($drawn, 'image/png', label: 'Result'),
    ],
));
```

The pictures of `start()` and `hit()` are the input, those of `finish()` the output. `label` is optional, cut to 100 characters and stored as given. `keepFor` is a number of hours after which this picture is deleted although the run stays.

You decide which pictures you hand over: the package neither knows nor asks what is on them. A photo of a person is personal data. Hand it over only when your privacy text covers it, and give it a short `keepFor`.

- Only jpeg, png, webp and gif are kept, judged by the bytes and never by the mime type you give. Anything else is dropped without an error, as is a picture over `max_bytes` or past `max_count`.
- A feature whose [texts are not kept](#personal-texts) stores no picture either.
- Each file is stored under `magic-starter/ai-runs/{run}/` with a random name, and the run's `pictures` column keeps its disk, path, type, side, label, size and expiry. A file is read and deleted from the disk it was written to, also after you change or empty the setting. Keep that disk configured until its pictures are pruned.
- A disk that fails is reported and never fails your call. The files are deleted again when the column cannot be saved, or when a transaction you hold open rolls back.
- The prune deletes them: see [Pruning](#pruning). `discard()` deletes them with the run. If you delete `ai_runs` rows yourself, delete their files first: the package hears of no such delete.
- Nothing looks for files without a row. One can stay behind when a worker dies between the write and the save, when the `COMMIT` itself fails, or when the disk refuses the delete after a rollback or a `discard()` (the reported message names the path). If that matters to you, also give the disk a lifecycle rule that expires `magic-starter/ai-runs/`.

---

<a name="tokens-and-cost"></a>
## Tokens and Cost

`AiUsage::$inputTokens` includes the cache reads and cache writes: they are subsets of it, the convention `laravel/ai` and the OpenTelemetry GenAI conventions use. A total is `input + output`, never `input + cacheRead`. A count the provider did not report stays `null` instead of becoming `0`, and a negative count throws.

`finish()` folds the run from its attempts:

- Token counts are summed, and a total stays `null` when no attempt reported it.
- `provider` and `model` come from the last attempt that succeeded. When none did, `model` keeps the value from `start()` and `provider` stays `null`.
- `attempts_count` is the number of recorded attempts.

`cost_usd` is a decimal string in US dollars with eight places at most, such as `0.00042`; never pass a float. The run's cost is the sum of its attempts, added in whole units of 1e-8 dollars so no float rounds it.

`costSource` is an `AiCostSource`: `PROVIDER` when the provider reported the charge, `COMPUTED` when you priced the reported tokens yourself, `UNPRICED` when the call had no known price. The run keeps the source its costed attempts share and reads `MIXED` when they differ.

---

<a name="masking"></a>
## Masking

Every body is masked and then capped when it is written, so a prompt that quoted a header never reaches the log in clear. Bodies are the run's `instructions`, `input`, `context`, `output`, `structured` and `errorMessage`, and an attempt's `errorMessage` and tool call `arguments` and `result`. Tool names and the other metadata are stored as given.

`SecretMasker` works in two passes:

1. On an array, every entry whose key is a sensitive name (compared case-insensitively) has its whole value replaced, whatever its type. The other entries are walked.
2. On every string, each pattern replaces its named group `secret` when it has one, and its whole match otherwise.

The replacement is `[redacted]`. The defaults live in code, as `SecretMasker::DEFAULT_PATTERNS` and `SecretMasker::DEFAULT_KEYS`, and always apply:

- The patterns cover OpenAI and Anthropic style `sk-` keys, Stripe `sk_live_`, `sk_test_` and `rk_live_` keys, GitHub, AWS, Google and Slack keys, JWTs, `Bearer` and `Basic` values (also written `Bearer:`), credentials inside a url (an empty user and a password holding `@` included), secret query parameters (`api_key`, `access_token`, `refresh_token`, `id_token`, `client_secret`, `password` and more) and PEM, OpenSSH and PGP private keys. A private key pasted without its `END` line is masked to the end of the text.
- The key names are `authorization`, `proxy-authorization`, `password`, `passwd`, `secret`, `token`, `auth_token`, `x-auth-token`, `api_key`, `api-key`, `apikey`, `x-api-key`, `access_token`, `refresh_token`, `id_token`, `client_secret`, `private_key`, `cookie` and `set-cookie`. They apply to array keys and to text: `password=hunter2`, `"token": "..."`, `X-Api-Key: ...` and `Authorization: Token ...` all keep the name and lose the value. A name glued to a longer word, such as `tokens:`, is not one.

The masker fails closed: a string the regex engine gives up on is replaced whole, because returning it would leak exactly the oversized body most likely to carry a pasted secret.

Add your own through `extra_patterns` and `extra_keys`, which extend the defaults and can never shorten them. Each pattern is a PCRE pattern with its delimiters; use a `(?<secret>...)` group to keep the surrounding text. A pattern that does not compile stops the application from booting, with a message naming it:

```php
// config/magic-starter.php
'ai_runs' => [
    'mask' => [
        'extra_patterns' => [
            '/\bacme_live_[A-Za-z0-9]{24}\b/',
            '/customer-token:\s*(?<secret>\S+)/i',
        ],
        'extra_keys' => [
            'x-tenant-secret',
        ],
    ],
],
```

Each string is first cut to `max_body_bytes` plus 64 KiB, so masking a multi-megabyte body stays fast, then masked, then cut to `max_body_bytes` on a character boundary with a `[truncated N bytes]` marker that counts every byte missing from the original. Masking comes before the final cut, and the extra 64 KiB keeps a secret that crosses the cap whole while the patterns read it. In an array body this applies to each string in it.

---

<a name="personal-texts"></a>
## Personal Texts

Masking finds secrets, not what people write. To keep them out of the log, name the features whose texts it may hold in a service provider's `boot()`:

```php
use AnilcanCakir\MagicStarter\MagicStarter;

MagicStarter::keepAiRunTextsUsing(
    fn (string $feature): bool => in_array($feature, ['digest.weekly', 'catalogue.research'], true),
);
```

A list of what may be kept is the safe way round: a feature you forget is masked. A prompt preview is recorded under the key of the prompt, which can differ from the task's key, so a list of what to mask has to name both.

The closure gets the run's `feature` as it is stored, cut to 100 characters, and answers whether its texts may be kept. For any answer but `true`:

| Stored as | What |
|:----------|:-----|
| `[masked]` | `input`, `output`, `error_message` of the run and of each attempt, and the `arguments` and `result` of each tool call. A value you did not give stays `null`. |
| Left out | `context` is `[]` and `structured` is `null`. |
| As given | `instructions`, the names of the tools offered and called, `prompt_hash`, model, tokens, cost, times, statuses, `error_class`, `finish_reason`, and the team, the subject and the starter. |

The instructions are kept, masked for secrets only, because they are your own wording. If you render personal data into them, hand the template to `AiRunStart` and not the rendered text.

- No [picture](#pictures) of such a feature is stored.
- Without a closure every text is stored, masked for secrets as above.
- A closure that throws is reported, the texts are not stored and the call goes on.
- The answer is taken in `start()` and kept in memory until `finish()`. When another process records the attempt or finishes the run, the recorder reads the run's `feature` once and asks again; a run it cannot read stores no text.
- It covers every run the package's recorder writes: `start()`, `hit()`, `attempt()` and `finish()`, and with them the [prompt preview](ai-prompts.md#testing-an-unsaved-body). Your own `RecordsAiRuns` implementation is not covered.
- Rows written before you set it keep their texts until the prune blanks them.

---

<a name="pruning"></a>
## Pruning

```bash
php artisan magic-starter:ai-runs:prune
php artisan magic-starter:ai-runs:prune --days=7
```

The command exists, and is scheduled hourly without overlapping, only while the feature is on, so the application needs the Laravel scheduler running. Hourly, because a daily sweep would leave a dead run `running` for up to a day. It does three things:

- **Blanks old bodies.** For runs and attempts older than `retention_days` (or `--days`, at least 1), it nulls the body columns and stamps `bodies_pruned_at`. A row is never deleted and its metadata (feature, status, usage, cost, durations, timestamps) is never touched, so spend and failure history outlive the prompts. It writes in chunks of 1000 keys.
- **Deletes pictures.** Every picture of a run older than `retention_days` (or `--days`), and earlier each one whose `keepFor` ran out; as the command runs hourly, a picture can outlive its `keepFor` by up to an hour. A file the disk refuses to delete stays listed on the run, and the next prune tries it again; the text bodies are blanked on time either way.
- **Closes abandoned runs.** A run still `running` after `abandon_after_minutes` (at least 1) has lost its caller, for example a worker that was killed between `start()` and `finish()`. It becomes `abandoned`, `finished_at` is stamped, and its provider, model, tokens and cost are folded from the attempts it did record, exactly as `finish()` would have, so its spend still counts. The stale runs are read in chunks of 1000 and each is closed with its own update, which only applies while the run is still `running`.

A table that does not exist is skipped, since the command can run before the migrations did.

---

<a name="admin-panel"></a>
## Admin Panel

With the [admin panel](../basics/admin-panel.md) installed and the feature on, the plugin adds two parts behind the panel's own access gate:

- **`AiRunResource`**, a read-only list and view of every run: started time, feature, status, prompt source, team, provider, model, attempts, tokens, cost and duration, with filters for feature, status, prompt source, team and a started date range. Statuses and sources use translated labels (`admin_ai.statuses.*` and `admin_ai.sources.*`, English and Turkish). A run is a reading of what a call did, so there is no create, edit or delete.
- **Pictures** on a run's page, above the bodies, input and output apart: a thumbnail of each with its label and size, opening in full size. The section shows only while the run has some. The file is streamed by an authenticated panel route to staff who pass `canAccessPanel()` and whom the resource lets in (`canAccess()`) and `view` the run (`canView()`). A resource of your own that narrows `canView()` also names its own page classes in `getPages()`, or the run's page keeps asking the package's resource. There is no public or signed URL.
- **`AiRunStatsWidget`**, on the dashboard: for the last 7 and 30 days, the run count, the failed share, the cost and the cache hit rate. It does not poll; reload the page for fresh figures. The rate is `cache_read_tokens` over `input_tokens`, taken only over the runs that reported both figures; with no such run, or no run at all for the failed share, it shows a dash. A [prompt preview](ai-prompts.md#testing-an-unsaved-body) serves no user and counts in none of these figures; what previews cost is written under the cost of a window that had any.

The resource is registered under the key `ai_runs`, so `MagicStarterPlugin::make()->withoutResources(['ai_runs'])` drops it like any other.

<a name="related-documentation"></a>
## Related Documentation

- [AI Tasks](./ai-tasks.md): the task's page that joins this with its other parts.
- [AI Prompt Overrides](./ai-prompts.md): the prompt source and hash a run records.
- [AI Model Settings](./ai-models.md): the settings hash a run records.
- [Admin Panel](../basics/admin-panel.md): the panel that hosts the run resource.
- [Configuration](../getting-started/configuration.md): `schedule.ai_runs_prune`.
