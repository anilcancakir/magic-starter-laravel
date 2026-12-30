# AI tasks

One admin page per AI task: its prompt, model, switch, limits, schedule and runs. Feature `ai-tasks`, off by default.

- Guide: `doc/guides/ai-tasks.md`

## Register

`app(AiTaskRegistry::class)->define()` in a provider's `boot()`: `key` (no slash; a run belongs to the task whose key is its `feature`), `label`, `description` (string or closure), optional `prompt`, `model`, `switch`, `limits` with `caps` (`AiTaskLimits`, each limit set in both or neither), `schedule` (cron, schedule timezone), `run` (`Closure(AiTaskStart)`), `covers` (other task keys).

`run` dispatches a job and returns. Pass `$start->startedBy` to every `AiRunStart`. Make the job `ShouldBeUnique` if two runs must not overlap: the package never refuses a start because a run is open.

## Read

`ResolvesAiTaskSettings::resolve($key)` answers `limits` (`maxSteps`, `maxTokens`, `maxRunCostUsd`, `maxDayCostUsd`; costs are decimal strings, null means no limit), `schedule`, `source`, `refused`. `spentToday($key)` answers today's cost from the run log (UTC day) or null. The package enforces no limit: check them before the call.

## Schedule

`magic-starter:ai-tasks:run-due` is registered every minute by the package; only Laravel's scheduler has to run. It needs a shared cache store across servers.

## Staff

`SavesAiTaskSettings`, `ResetsAiTaskSettings`, `StartsAiTasks` are bound to the package's actions; rebind to change them.
