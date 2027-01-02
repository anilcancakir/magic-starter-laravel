<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Enums\AiCostSource;
use AnilcanCakir\MagicStarter\Enums\AiPromptSource;
use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One model call a host application recorded: which feature made it, how it
 * ended ({@see AiRunStatus}), what it cost, and, until the prune blanks them,
 * the bodies that went in and came out.
 *
 * Only the recorder writes this table, with values the host already holds, so
 * the model validates nothing. `team_id` and `subject_*` are plain strings with
 * no foreign key, so a run outlives the team and the subject it names and the
 * relations then read null. `cost_usd` reads back as a decimal string, never a
 * float, to keep eight places exact.
 *
 * `expires_at` of a picture is an ISO 8601 time, and null keeps it as long as the bodies.
 *
 * @phpstan-type AiRunPictureEntry array{id: string, side: 'input'|'output', disk: string, path: string, mime: string,
 *                                      label: string|null, size: int, expires_at: string|null}
 *
 * @property string|int $id
 * @property string|null $team_id
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string $feature
 * @property AiPromptSource $source
 * @property string|null $prompt_hash
 * @property string|null $settings_hash
 * @property AiRunStatus $status
 * @property string|int|null $source_run_id
 * @property string|null $provider
 * @property string|null $model
 * @property int $attempts_count
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property int|null $cache_read_tokens
 * @property int|null $cache_write_tokens
 * @property int|null $reasoning_tokens
 * @property string|null $cost_usd
 * @property AiCostSource|null $cost_source
 * @property int|null $duration_ms
 * @property string|null $error_class
 * @property string|null $instructions
 * @property string|null $input
 * @property array<string, mixed>|null $context
 * @property array<int, mixed>|null $tools
 * @property string|null $output
 * @property array<string, mixed>|null $structured
 * @property string|null $error_message
 * @property Carbon|null $bodies_pruned_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $started_by
 * @property list<AiRunPictureEntry>|null $pictures
 * @property-read Model|null $team
 * @property-read Model|null $subject
 * @property-read AiRun|null $sourceRun
 * @property-read Collection<int, AiRunAttempt> $attempts
 */
class AiRun extends Model
{
    use ConditionallyUsesUuids;

    protected $table = 'ai_runs';

    /** @var list<string> */
    protected $fillable = [
        'team_id',
        'subject_type',
        'subject_id',
        'feature',
        'source',
        'prompt_hash',
        'settings_hash',
        'started_by',
        'status',
        'source_run_id',
        'provider',
        'model',
        'attempts_count',
        'input_tokens',
        'output_tokens',
        'cache_read_tokens',
        'cache_write_tokens',
        'reasoning_tokens',
        'cost_usd',
        'cost_source',
        'duration_ms',
        'error_class',
        'instructions',
        'input',
        'context',
        'tools',
        'output',
        'structured',
        'error_message',
        'bodies_pruned_at',
        'started_at',
        'finished_at',
        'pictures',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AiRunStatus::class,
            'source' => AiPromptSource::class,
            'cost_source' => AiCostSource::class,
            'context' => 'array',
            'tools' => 'array',
            'structured' => 'array',
            'pictures' => 'array',
            'cost_usd' => 'decimal:8',
            'bodies_pruned_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * The pictures stored with the run, or none for a run without any and for an application that has not run
     * the migration of the `pictures` column.
     *
     * @return list<AiRunPictureEntry>
     */
    public function storedPictures(): array
    {
        $pictures = array_key_exists('pictures', $this->getAttributes()) ? $this->getAttribute('pictures') : null;

        return is_array($pictures) ? array_values($pictures) : [];
    }

    /**
     * The run columns its attempts decide: provider, model, usage and cost.
     *
     * One fold for every way a run closes, the recorder's `finish()` and the
     * prune's abandon pass alike, so an abandoned run keeps the tokens and the
     * cost its attempts reported. Provider and model come from the last leg that
     * succeeded and are left out when none did, so the run keeps the model it
     * was opened with. A total stays null when no attempt reported it.
     *
     * @param  Collection<int, AiRunAttempt>  $attempts  First attempt first.
     * @return array<string, mixed>
     */
    public static function foldAttempts(Collection $attempts): array
    {
        $totals = [
            'attempts_count' => $attempts->count(),
            'input_tokens' => self::sumOf($attempts, 'input_tokens'),
            'output_tokens' => self::sumOf($attempts, 'output_tokens'),
            'cache_read_tokens' => self::sumOf($attempts, 'cache_read_tokens'),
            'cache_write_tokens' => self::sumOf($attempts, 'cache_write_tokens'),
            'reasoning_tokens' => self::sumOf($attempts, 'reasoning_tokens'),
            'cost_usd' => self::costOf($attempts),
            'cost_source' => self::costSourceOf($attempts),
        ];

        $succeeded = $attempts->last(
            static fn (AiRunAttempt $attempt): bool => $attempt->status === AiRunStatus::SUCCEEDED,
        );

        if ($succeeded !== null) {
            $totals['provider'] = $succeeded->provider;
            $totals['model'] = $succeeded->model;
        }

        return $totals;
    }

    /**
     * The provider calls inside this run, first attempt first.
     *
     * @return HasMany<AiRunAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(AiRunAttempt::class, 'ai_run_id')->orderBy('attempt');
    }

    /**
     * The team the call was made for, or null when it had none or that team was deleted.
     *
     * @return BelongsTo<Model, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(MagicStarter::teamModel(), 'team_id');
    }

    /**
     * The record the call was about, resolved from `subject_type` as it was
     * written, or null when the run had none or that record was deleted.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The run whose stored answer this `cache_hit` run served, or null for any other run or once that run was deleted.
     *
     * @return BelongsTo<AiRun, $this>
     */
    public function sourceRun(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_run_id');
    }

    /**
     * @param  Collection<int, AiRunAttempt>  $attempts
     */
    private static function sumOf(Collection $attempts, string $column): ?int
    {
        $reported = $attempts->pluck($column)->filter(static fn (mixed $value): bool => $value !== null);

        return $reported->isEmpty() ? null : (int) $reported->sum();
    }

    /**
     * The summed cost as a decimal string, added in whole 1e-8 dollar units so
     * no float ever rounds it. The `decimal:8` cast reads every value back with
     * exactly eight places.
     *
     * @param  Collection<int, AiRunAttempt>  $attempts
     */
    private static function costOf(Collection $attempts): ?string
    {
        $reported = $attempts->pluck('cost_usd')->filter(static fn (mixed $value): bool => $value !== null);

        if ($reported->isEmpty()) {
            return null;
        }

        return self::usdFromUnits((int) $reported->sum(self::usdUnits(...)));
    }

    /**
     * A decimal string of dollars as whole 1e-8 dollar units, the unit every sum of costs is made in.
     * Digits past the eighth decimal are dropped.
     */
    public static function usdUnits(string $usd): int
    {
        [$dollars, $fraction] = explode('.', $usd . '.');

        return (int) $dollars * 100_000_000 + (int) substr(str_pad($fraction, 8, '0'), 0, 8);
    }

    /**
     * Whole 1e-8 dollar units, zero or more, as a decimal string with eight places.
     */
    public static function usdFromUnits(int $units): string
    {
        return intdiv($units, 100_000_000) . '.' . str_pad((string) ($units % 100_000_000), 8, '0', STR_PAD_LEFT);
    }

    /**
     * The one source every costed attempt shares, or MIXED when they differ.
     *
     * @param  Collection<int, AiRunAttempt>  $attempts
     */
    private static function costSourceOf(Collection $attempts): ?AiCostSource
    {
        $sources = $attempts->pluck('cost_source')
            ->filter(static fn (?AiCostSource $source): bool => $source !== null)
            ->map(static fn (AiCostSource $source): string => $source->value)
            ->unique()
            ->values();

        return match ($sources->count()) {
            0 => null,
            1 => AiCostSource::from((string) $sources->first()),
            default => AiCostSource::MIXED,
        };
    }
}
