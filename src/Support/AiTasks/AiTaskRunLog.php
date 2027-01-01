<?php

namespace AnilcanCakir\MagicStarter\Support\AiTasks;

use AnilcanCakir\MagicStarter\Enums\AiPromptSource;
use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\AiRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use PDOException;

/**
 * What the run log says about a task, read by the `feature` names that belong to it.
 *
 * A prompt preview serves no user, so it counts in no figure here but {@see self::spentToday()}, whose money
 * was spent all the same. Costs are summed in whole 1e-8 dollars. Every answer is null while the ai-runs
 * feature is off or its table is missing.
 */
class AiTaskRunLog
{
    /** The days the figures of the list span. */
    public const FIGURE_DAYS = 7;

    private bool $seenTable = false;

    public function available(): bool
    {
        if (! Features::hasAiRunFeatures()) {
            return false;
        }

        if ($this->seenTable) {
            return true;
        }

        try {
            return $this->seenTable = Schema::hasTable('ai_runs');
        } catch (PDOException $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * What the runs started since midnight UTC cost, previews included, as a decimal string.
     *
     * @param  list<string>  $features
     */
    public function spentToday(array $features): ?string
    {
        if (! $this->available()) {
            return null;
        }

        $midnight = now()->utc()->startOfDay()->setTimezone((string) config('app.timezone'));

        $units = $this->query($features)
            ->where('started_at', '>=', $midnight)
            ->toBase()
            ->selectRaw('coalesce(sum(round(cost_usd * 100000000)), 0) as units')
            ->value('units');

        return AiRun::usdFromUnits((int) round((float) $units));
    }

    /**
     * The runs of the last {@see self::FIGURE_DAYS} days: how many, how many failed and what they cost.
     *
     * `cache_input` and `cache_read` are the input tokens and those among them the provider read from its cache,
     * summed over the runs that reported both; a run that left either null says nothing about the cache.
     *
     * @param  list<string>  $features
     * @return array{runs: int, failed: int, cost: string, cache_input: int, cache_read: int}|null
     */
    public function figures(array $features): ?array
    {
        if (! $this->available()) {
            return null;
        }

        $qualifies = 'input_tokens is not null and cache_read_tokens is not null';

        $totals = $this->query($features)
            ->where('source', '!=', AiPromptSource::PREVIEW->value)
            ->where('started_at', '>=', now()->subDays(self::FIGURE_DAYS))
            ->toBase()
            ->selectRaw(
                "count(*) as runs,
                coalesce(sum(case when status = ? then 1 else 0 end), 0) as failed,
                coalesce(sum(round(cost_usd * 100000000)), 0) as units,
                coalesce(sum(case when {$qualifies} then input_tokens else 0 end), 0) as cache_input,
                coalesce(sum(case when {$qualifies} then cache_read_tokens else 0 end), 0) as cache_read",
                [AiRunStatus::FAILED->value],
            )
            ->first();

        return [
            'runs' => (int) ($totals->runs ?? 0),
            'failed' => (int) ($totals->failed ?? 0),
            'cost' => AiRun::usdFromUnits((int) round((float) ($totals->units ?? 0))),
            'cache_input' => (int) ($totals->cache_input ?? 0),
            'cache_read' => (int) ($totals->cache_read ?? 0),
        ];
    }

    /**
     * The newest run that is not a preview.
     *
     * @param  list<string>  $features
     */
    public function lastRun(array $features): ?AiRun
    {
        if (! $this->available()) {
            return null;
        }

        return $this->query($features)
            ->where('source', '!=', AiPromptSource::PREVIEW->value)
            ->orderByDesc('started_at')
            ->first(['id', 'feature', 'status', 'started_at']);
    }

    /**
     * The newest runs, previews included.
     *
     * @param  list<string>  $features
     * @return Collection<int, AiRun>
     */
    public function recent(array $features, int $limit): Collection
    {
        if (! $this->available()) {
            return new Collection;
        }

        return $this->query($features)
            ->orderByDesc('started_at')
            ->limit($limit)
            ->get(['id', 'feature', 'source', 'status', 'model', 'cost_usd', 'duration_ms', 'started_at']);
    }

    /**
     * How many runs are still open, previews and other people's runs included.
     *
     * @param  list<string>  $features
     */
    public function openRuns(array $features): int
    {
        return $this->available()
            ? $this->query($features)->where('status', AiRunStatus::RUNNING->value)->count()
            : 0;
    }

    /**
     * @param  list<string>  $features
     * @return Builder<AiRun>
     */
    private function query(array $features): Builder
    {
        return AiRun::query()->whereIn('feature', $features);
    }
}
