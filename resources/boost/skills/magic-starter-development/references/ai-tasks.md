# AI tasks

One admin page per AI task: its prompt, model, switch, limits, schedule and runs. Feature `ai-tasks`, off by default.

- Guide: `doc/guides/ai-tasks.md`

## Register

`app(AiTaskRegistry::class)->define()` in a provider's `boot()`: `key` (no slash; a run belongs to the task whose key is its `feature`), `label`, `description` (string or closure), optional `prompt`, `model`, `switch`, `limits` with `caps` (`AiTaskLimits`, each limit set in both or neither), `schedule` (cron, schedule timezone), `run` (`Closure(AiTaskStart)`), `covers` (other task keys), `schedulable` (default `true`; `false` leaves only "Run now" and cannot be combined with `schedule`).

`run` dispatches a job and returns. Pass `$start->startedBy` to every `AiRunStart`. Make the job `ShouldBeUnique` if two runs must not overlap: the package never refuses a start because a run is open.

## Read

`ResolvesAiTaskSettings::resolve($key)` answers `limits` (`maxSteps`, `maxTokens`, `maxRunCostUsd`, `maxDayCostUsd`; costs are decimal strings, null means no limit), `schedule`, `source`, `refused`. `spentToday($key)` answers today's cost from the run log (UTC day) or null. The package enforces no limit: check them before the call. For the day limit ask `ChecksAiTaskDayLimits::isPastDayLimit($key)`; it is false without the run log, which the day limit needs.

## Personal texts in the run log

When a feature's prompts or answers hold what a person wrote, set `MagicStarter::keepAiRunTextsUsing(fn (string $feature): bool => ...)` in a provider's `boot()`, as a list of the features whose texts may be kept (a prompt preview asks with the prompt's key, not the task's). For a feature it does not answer `true` for, the recorder stores `[masked]` instead of the input, output, error messages, tool arguments and results, and no context or structured answer. `instructions` are always kept: pass the template to `AiRunStart`, never a text with personal data rendered in. An app's own `RecordsAiRuns` is not covered, so do not replace the recorder to mask.

## Schedule

`magic-starter:ai-tasks:run-due` is registered every minute by the package; only Laravel's scheduler has to run. The entry is skipped while no schedulable task has a schedule, in code or saved by staff. A task you start from your own schedule takes `schedulable: false`, so staff get no schedule editor that competes with it. It needs a shared cache store across servers.

## Staff

`SavesAiTaskSettings`, `ResetsAiTaskSettings`, `StartsAiTasks` are bound to the package's actions; rebind to change them.
