# AI Tasks

One place in the admin panel for each AI task of your application: what it is, its prompt and model, whether it is on, its limits, when it runs by itself, and what its last runs did and cost.

- [Quick Reference](#quick-reference)
- [Introduction](#introduction)
- [Enabling](#enabling)
- [Registering a Task](#registering-a-task)
- [Starting the Work](#starting-the-work)
- [Limits](#limits)
- [The Schedule](#the-schedule)
- [The Panel](#the-panel)
- [Trying a Prompt](#trying-a-prompt)
- [Failure Mode](#failure-mode)
- [Related Documentation](#related-documentation)

<a name="quick-reference"></a>
## Quick Reference

| Item | Value |
|:-----|:------|
| Feature | `Features::aiTasks()`, then `php artisan magic-starter:install --features=ai-tasks` and `php artisan migrate`. |
| Register | `AiTaskRegistry::define()` in a service provider's `boot()`. |
| Read | `ResolvesAiTaskSettings::resolve($key)` answers `limits`, `schedule`, `source` and `refused`; `spentToday($key)` today's cost. |
| Day limit | `ChecksAiTaskDayLimits::isPastDayLimit($key)`, asked before a call. |
| Schedule | `magic-starter:ai-tasks:run-due`, registered every minute while the feature is on and skipped while no task has a schedule. |
| Panel | `AiTaskResource`, under the key `ai_tasks`, first in the AI group. |
| Audit | `ai_task.saved`, `ai_task.reset`, `ai_task.started`, with the key in the context. |

<a name="introduction"></a>
## Introduction

The [run log](ai-runs.md), the [prompt overrides](ai-prompts.md), the [model settings](ai-models.md) and the [remote switches](remote-switches.md) each show one side of an AI task. This feature joins them: you name the task once, and staff see and manage all of it on one page.

It works beside any mix of the other features and shows only the parts that are on. The package never calls a model and enforces no limit; your code reads the limits before a call, as it reads the model settings.

---

<a name="enabling"></a>
## Enabling

```php
// config/magic-starter.php
'features' => [
    Features::aiTasks(),
],
```

```bash
php artisan magic-starter:install --features=ai-tasks,ai-runs
php artisan migrate
```

The feature owns `create_ai_task_overrides_table.php`. The run log owns `add_started_by_to_ai_runs_table.php`, a nullable column for who started a run by hand; an application that upgrades the package has to publish it again with `ai-runs` listed. Without that column runs are recorded without the starter.

Use a cache store every server shares (Redis, database or file on a shared disk): the settings are read through it, and the scheduler and "Run now" claim their starts in it.

`ai_tasks.lookback_minutes` (10) is how far back the scheduler looks for a due minute it missed.

---

<a name="registering-a-task"></a>
## Registering a Task

```php
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskLimits;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskStart;

public function boot(AiTaskRegistry $tasks): void
{
    $tasks->define(
        key: 'digest.weekly',
        label: 'Weekly digest',
        description: fn (): string => __('tasks.digest'),
        switch: 'digest',
        limits: new AiTaskLimits(maxSteps: 6, maxTokens: 4000, maxRunCostUsd: '0.20', maxDayCostUsd: '5'),
        caps: new AiTaskLimits(maxSteps: 12, maxTokens: 16000, maxRunCostUsd: '1', maxDayCostUsd: '25'),
        schedule: '0 6 * * 1',
        run: fn (AiTaskStart $start) => WriteDigests::dispatch($start->startedBy),
    );
}
```

| Argument | Meaning |
|:---------|:--------|
| `key` | The task's name, up to 100 characters without a slash. A run belongs to the task whose name is its `feature`. |
| `label`, `description` | What staff read; the description is one sentence, a string or a closure. |
| `prompt`, `model` | The keys of its prompt and model settings. Left out, the task's own key is used when something is registered under it. |
| `switch` | The key of the remote switch that turns it off. |
| `limits`, `caps` | The code defaults and the most staff may set. Set both for a limit or neither: a task has only the limits it declares. |
| `schedule` | A cron expression in the application's schedule timezone (`app.schedule_timezone`, else `app.timezone`). |
| `run` | Starts the task. |
| `covers` | Other task keys, for one run that spans several tasks. |
| `schedulable` | `true` by default. `false` for a task the package never starts by itself; see [The Schedule](#the-schedule). |

A mistake of the task itself (a key taken twice, a default above its cap, a schedule that does not parse or that is given with `schedulable: false`) throws at boot. A prompt, model, switch or covered task that nobody registers is found when it is first read, because the registries fill in any order: the list and the scheduler report it, and only that task shows the fault and does not start.

`covers` gives one task the runs of others: its last runs, figures and `spentToday` read its own key and the covered ones. It usually has no prompt or model of its own and owns `run`, the schedule and the switch.

---

<a name="starting-the-work"></a>
## Starting the Work

`run` receives an `AiTaskStart` with the `key`, the `trigger` (`AiTaskTrigger::SCHEDULE` or `AiTaskTrigger::STAFF`) and `startedBy`, the staff member's key or null. It queues the work and returns quickly: the scheduler calls it inside its own run, and "Run now" inside a web request. Pass `startedBy` to every run you open:

```php
$runs->start(new AiRunStart(feature: 'digest.weekly', startedBy: $this->startedBy));
```

Nothing stops a start while an earlier run is open: previews and other people's runs log under the same name, and nothing is logged between the dispatch and the first call. Overlap is the job's own concern:

```php
final class WriteDigests implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int|string|null $startedBy = null) {}
}
```

---

<a name="limits"></a>
## Limits

```php
$settings = app(ResolvesAiTaskSettings::class)->resolve('digest.weekly');

$settings->limits->maxSteps;        // int or null
$settings->limits->maxTokens;       // int or null
$settings->limits->maxRunCostUsd;   // decimal string or null
$settings->limits->maxDayCostUsd;   // decimal string or null

app(ResolvesAiTaskSettings::class)->spentToday('digest.weekly'); // decimal string, null without the run log
```

Money is a decimal string, never a float. A null limit means the task has none, and staff cannot set one. `spentToday` sums the runs started since midnight UTC, previews included. The package enforces nothing: check the limits before you call the model.

For the day limit, ask the package instead of comparing the two strings yourself:

```php
if (app(ChecksAiTaskDayLimits::class)->isPastDayLimit('digest.weekly')) {
    return;
}
```

`isPastDayLimit` is true once `spentToday` has reached `maxDayCostUsd`. It is false for a task without a day limit, and also while the spend is not recorded (the run log off, or its table missing), so the day limit needs the run log. A run counts once it has finished, so calls made side by side can together pass the limit. When the database fails while the spend is summed, the exception reaches you; when it fails already at the first look for the table, the failure is reported and the answer is false, as for a missing table. If you bind your own `ResolvesAiTaskSettings`, bind `ChecksAiTaskDayLimits` too: the package's answer reads its own resolver.

Each stored value of staff is judged alone. One the task no longer accepts, such as a limit above a lowered cap, is ignored, named in `refused` and shown as not applied, and the code default answers for that value only. A refused limit never brings the code schedule back.

Staff save through `SavesAiTaskSettings` and reset through `ResetsAiTaskSettings`; "Run now" goes through `StartsAiTasks`. Swap any of them like another [action contract](../architecture/action-contracts.md). A save made from an older version than the stored one is refused, so an old form never undoes a newer change. There is no table of versions: the old and the new values go into the audit context.

---

<a name="the-schedule"></a>
## The Schedule

With the feature on the package registers `magic-starter:ai-tasks:run-due` every minute, with `onOneServer()` and `withoutOverlapping(5)`. Your application only needs Laravel's scheduler running. The settings are read in that minute, so what staff save applies from the next one without a deploy.

`schedule:run` skips the entry, and starts no process for it, while no task that has a `run` and is `schedulable` has a code schedule or one staff saved. A database that cannot answer that lets the command start, which reports it.

Staff choose off, once a day at an hour, or every 1, 2, 3, 4, 6, 8 or 12 hours, never more often than hourly. A code schedule the form cannot express is shown as its cron expression.

Give a task `schedulable: false` when you start it yourself, for example from your own Laravel schedule with a window of hours to stay out of, and want only **Run now** in the panel:

```php
$tasks->define(
    key: 'catalogue.refresh',
    label: 'Catalogue refresh',
    description: 'Rewrites the product texts.',
    run: fn (AiTaskStart $start) => RefreshCatalogue::dispatch($start->startedBy),
    schedulable: false,
);
```

Its page has no schedule card and no schedule editor, and a save that carries a schedule is refused. A schedule stored before you set the flag is ignored; **Reset to the code defaults** clears it.

- The command looks back `ai_tasks.lookback_minutes`, so a minute the scheduler missed is caught up. Due minutes from before the schedule was last saved are ignored.
- A task and its due minute are claimed with an atomic cache add, then on the task's row, before it starts. A start is at most once. Across servers the cache claim needs a shared store; the row's last due minute also stops a second start after a deploy cleared the cache.
- A switched-off task is not started, by the schedule or by hand. A start has no client, so only the switch's all-clients rule counts: a rule limited to platforms does not stop it.
- A throw of one task is reported and does not stop the others.

---

<a name="the-panel"></a>
## The Panel

With the [admin panel](../basics/admin-panel.md) installed, **AI tasks** is the first item of the AI group. `MagicStarterPlugin::make()->withoutResources(['ai_tasks'])` drops it.

The list shows each registered task with its state, model, whether staff changed its prompt, model, limits or schedule, the next start, the last run, and over the last 7 days the runs, the failed share, the cost and how much of the input the provider read from its cache. Previews are left out of those figures. The cache share is `cache_read_tokens` over `input_tokens` of the runs that reported both; when none did, the list shows a dash and the task's page leaves it out. Reading never creates a row.

A task's page shows its description, a card each for the prompt, the model and the switch with a link to their workbench, the limits and the schedule with their editors (no schedule for a task that is not `schedulable`), the cache share and the last 20 runs. **Run now** asks for confirmation and names what is left of the day limit, shows whether a run is open, is disabled while the task cannot start, and refuses a second start by hand within 60 seconds. The run's page links back to the task and names who started it.

---

<a name="trying-a-prompt"></a>
## Trying a Prompt

A prompt may carry examples the [preview](ai-prompts.md#testing-an-unsaved-body) offers under **Fill in an example**:

```php
$prompts->define(
    key: 'digest.weekly',
    label: 'Weekly digest',
    body: fn (): string => 'Summarise the week.',
    boundary: fn (): string => 'Answer in plain text.',
    samples: [
        'A quiet week' => fn (): string => 'No incidents.',
    ],
);
```

An example longer than the preview accepts is refused. Typing by hand stays possible, and the result links to the page of its run, which lists the tool calls step by step.

---

<a name="failure-mode"></a>
## Failure Mode

| Situation | What happens |
|:----------|:-------------|
| The `ai_task_overrides` table is missing | The code defaults answer and the scheduler runs the code schedules, with a warning. |
| The database cannot be read | `resolve()` answers the code defaults with one warning; the scheduler starts nothing and reports it. |
| The run log is off or its table missing | No figures, `spentToday` answers null and `isPastDayLimit` false. |

---

<a name="related-documentation"></a>
## Related Documentation

- [AI Run Log](./ai-runs.md)
- [AI Prompt Overrides](./ai-prompts.md)
- [AI Model Settings](./ai-models.md)
- [Remote Switches](./remote-switches.md)
