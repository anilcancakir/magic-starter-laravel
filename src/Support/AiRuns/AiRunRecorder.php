<?php

namespace AnilcanCakir\MagicStarter\Support\AiRuns;

use AnilcanCakir\MagicStarter\Contracts\DiscardsAiRuns;
use AnilcanCakir\MagicStarter\Contracts\RecordsAiRuns;
use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Models\AiRunAttempt;
use Closure;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\JsonEncodingException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Throwable;

/**
 * The default {@see RecordsAiRuns}: writes `ai_runs` and `ai_run_attempts`
 * synchronously, with the same failure contract as the billing recorder.
 *
 * - Every write builds its model and runs in its own `DB::transaction()`, a
 *   SAVEPOINT whenever the host already opened one. On PostgreSQL a failed
 *   statement aborts the whole transaction and turns its COMMIT into a
 *   ROLLBACK, so a failed log row would otherwise take the host's own writes
 *   with it. A {@see PDOException} (a {@see QueryException}, a
 *   {@see DeadlockException}, or the bare one Laravel rethrows when BEGIN
 *   cannot reconnect after a lost connection) and a {@see JsonEncodingException}
 *   are caught and logged at error level; anything else is a bug and propagates.
 * - A missing table (an application that upgraded without migrating) skips the
 *   write with one warning per process and per table, so a missing attempts
 *   table still leaves the runs. Only a table that EXISTS is remembered: a
 *   worker started before the migration starts writing once it has run.
 * - Every value is made storable first: invalid UTF-8 is scrubbed and NUL bytes
 *   (which PostgreSQL refuses) are stripped from every string, a NAN or INF
 *   becomes null, an object becomes the array its JSON form decodes to, and
 *   each metadata string is cut to its column's width.
 * - Bodies are cut to `max_body_bytes` plus {@see self::MASK_LOOKAHEAD_BYTES}
 *   so masking a huge body stays cheap, masked by {@see SecretMasker}, and then
 *   capped at `magic-starter.ai_runs.max_body_bytes` on a character boundary
 *   with a `[truncated N bytes]` marker. Masking comes before the cap, and the
 *   lookahead keeps a secret that crosses the cap whole while it is masked. In
 *   an array body (context, structured, tool calls) this applies to each string.
 * - Pictures are files on `magic-starter.ai_runs.pictures.disk`, described by the `pictures` column. They are
 *   written once the run row exists and deleted again when the column cannot be saved or a transaction the host
 *   holds open rolls back. Any failure around them is reported and never thrown.
 * - For a feature whose texts {@see MagicStarter::keepAiRunTextsUsing()} does not
 *   keep, no body but the instructions is stored, and no picture. The answer is taken when the run
 *   opens and remembered until it is finished or discarded; for a run another
 *   process opened it is asked again with the `feature` of the row. Whenever the
 *   answer cannot be known, the texts are not stored.
 *
 * Bound as a singleton, so each table check costs one query per worker. Both memories are by table and by run
 * key alone: an application that switches databases within a worker forgets the instance at each switch.
 *
 * @phpstan-import-type AiRunPictureEntry from AiRun
 */
class AiRunRecorder implements DiscardsAiRuns, RecordsAiRuns
{
    /**
     * The cap when the published config leaves `max_body_bytes` out.
     */
    public const DEFAULT_MAX_BODY_BYTES = 262144;

    /**
     * Stored in place of each text the application does not let the log keep.
     */
    public const MASKED_TEXT = '[masked]';

    /**
     * How many open runs keep their answer in memory. A worker lives long and a run may never be finished; the
     * answer of an older one is found again through its row.
     */
    public const REMEMBERED_RUNS = 256;

    /**
     * Text kept past the cap while masking, so a secret that starts before the
     * cap is still whole when the patterns read it.
     */
    private const MASK_LOOKAHEAD_BYTES = 65536;

    private const TRUNCATED = '[truncated %d bytes]';

    /**
     * The pre-cut's marker sits on a line of its own, so a secret cut mid-value
     * (an unclosed quote, an unquoted value) ends before it and the masker
     * neither swallows the count nor stops short of the secret.
     */
    private const PRECUT_TRUNCATED = "\n" . self::TRUNCATED;

    private const TRUNCATED_TAIL = '/\n?\[truncated (\d+) bytes\]\z/';

    /**
     * Column widths, in characters, of the metadata strings a host hands over.
     *
     * @var array<string, int>
     */
    private const WIDTHS = [
        'team_id' => 255,
        'subject_type' => 255,
        'subject_id' => 255,
        'feature' => 100,
        'prompt_hash' => 64,
        'settings_hash' => 64,
        'started_by' => 255,
        'provider' => 64,
        'model' => 128,
        'finish_reason' => 64,
        'error_class' => 255,
    ];

    private const RUNS = 'ai_runs';

    private const ATTEMPTS = 'ai_run_attempts';

    /**
     * Tables, and the columns added later, whose warning this process already wrote.
     *
     * @var array<string, true>
     */
    private static array $warnedMissingTables = [];

    /**
     * Tables, and the columns added later, seen to exist; never forgotten, see the class docblock.
     *
     * @var array<string, true>
     */
    private array $seenTables = [];

    /**
     * Whether the texts of an open run are kept, by its key, oldest first; see {@see self::REMEMBERED_RUNS}.
     *
     * @var array<int|string, bool>
     */
    private array $keptTexts = [];

    public function start(AiRunStart $start): int|string|null
    {
        if (! Features::hasAiRunFeatures()) {
            return null;
        }

        $keeps = $this->keepsTexts($this->feature($start));

        $run = $this->insert([
            ...$this->opening($start, $keeps),
            'status' => AiRunStatus::RUNNING,
            'started_at' => now(),
        ]);

        if ($run !== null) {
            $this->remember($run, $keeps);
            $this->storePictures($run, 'input', $start->pictures, $keeps);
        }

        return $run;
    }

    public function hit(AiRunStart $start, int|string $sourceRunId): int|string|null
    {
        if (! Features::hasAiRunFeatures()) {
            return null;
        }

        // A hit has no attempt to fold, so its zero spend is written here: every token column 0,
        // the decimal column's zero and no cost source, which AiRun::foldAttempts() also answers
        // for a run with no attempts.
        $keeps = $this->keepsTexts($this->feature($start));

        $run = $this->insert([
            ...$this->opening($start, $keeps),
            'status' => AiRunStatus::CACHE_HIT,
            'source_run_id' => $sourceRunId,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'cache_read_tokens' => 0,
            'cache_write_tokens' => 0,
            'reasoning_tokens' => 0,
            'cost_usd' => '0',
            'cost_source' => null,
            'duration_ms' => 0,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        if ($run !== null) {
            $this->storePictures($run, 'input', $start->pictures, $keeps);
        }

        return $run;
    }

    public function attempt(int|string|null $run, AiRunAttemptData $attempt): void
    {
        if ($run === null) {
            return;
        }

        $masker = SecretMasker::fromConfig();
        $keeps = $this->keepsTextsOf($run);

        $attributes = [
            'ai_run_id' => $run,
            'attempt' => $attempt->attempt,
            'provider' => (string) $this->meta('provider', $attempt->provider),
            'model' => $this->meta('model', $attempt->model),
            'status' => $attempt->status,
            'http_status' => $attempt->httpStatus,
            'finish_reason' => $this->meta('finish_reason', $attempt->finishReason),
            'error_class' => $this->meta('error_class', $attempt->errorClass),
            'input_tokens' => $attempt->usage?->inputTokens,
            'output_tokens' => $attempt->usage?->outputTokens,
            'cache_read_tokens' => $attempt->usage?->cacheReadTokens,
            'cache_write_tokens' => $attempt->usage?->cacheWriteTokens,
            'reasoning_tokens' => $attempt->usage?->reasoningTokens,
            'cost_usd' => $attempt->costUsd,
            'cost_source' => $attempt->costSource,
            'duration_ms' => $attempt->durationMs,
            'tool_calls' => $this->toolCalls($masker, $keeps, $attempt->toolCalls),
            'error_message' => $this->text($masker, $keeps, $attempt->errorMessage),
            'started_at' => $attempt->startedAt,
            'finished_at' => now(),
        ];

        $this->write(self::ATTEMPTS, static fn (): bool => (new AiRunAttempt)->fill($attributes)->save(), [
            'run' => $run,
            'attempt' => $attempt->attempt,
        ]);
    }

    public function finish(int|string|null $run, AiRunOutcome $outcome): void
    {
        if ($run === null) {
            return;
        }

        $masker = SecretMasker::fromConfig();
        $keeps = $this->keepsTextsOf($run);
        unset($this->keptTexts[$run]);

        $closing = [
            'status' => $outcome->status,
            'duration_ms' => $outcome->durationMs,
            'error_class' => $this->meta('error_class', $outcome->errorClass),
            'output' => $this->text($masker, $keeps, $outcome->output),
            'structured' => $keeps ? $this->body($masker, $outcome->structured) : null,
            'error_message' => $this->text($masker, $keeps, $outcome->errorMessage),
            'finished_at' => now(),
        ];

        $attemptsReadable = $this->tableExists(self::ATTEMPTS);

        $this->write(self::RUNS, function () use ($run, $closing, $attemptsReadable): void {
            $row = AiRun::query()->find($run);

            if ($row === null) {
                return;
            }

            $attempts = $attemptsReadable ? $row->attempts()->get() : new Collection;

            $row->fill([
                ...$closing,
                ...AiRun::foldAttempts($attempts),
            ])->save();
        }, [
            'run' => $run,
        ]);

        $this->storePictures($run, 'output', $outcome->pictures, $keeps);
    }

    public function discard(int|string|null $run): void
    {
        if ($run === null) {
            return;
        }

        unset($this->keptTexts[$run]);

        $pictures = [];

        $deleted = $this->write(self::RUNS, static function () use ($run, &$pictures): void {
            $pictures = AiRun::query()->lockForUpdate()->find($run)?->storedPictures() ?? [];

            AiRun::query()->whereKey($run)->delete();
        }, [
            'run' => $run,
        ]);

        // The delete fires no model event, and the files go only once the row is gone for good.
        if ($deleted && $pictures !== []) {
            $this->deleteOnCommit($pictures);
        }
    }

    /**
     * Write the pictures of one side and add them to the run's row, in that order: a file is part of no
     * transaction, so it is written only for a row that exists and deleted again when the row cannot name it.
     * Never throws.
     *
     * @param  'input'|'output'  $side
     * @param  list<AiRunPicture>  $pictures
     */
    private function storePictures(int|string $run, string $side, array $pictures, bool $keeps): void
    {
        $disk = AiRunPictureStore::disk();

        if ($pictures === [] || ! $keeps || $disk === null || ! $this->columnExists('pictures')) {
            return;
        }

        $written = [];
        $saved = false;

        try {
            $room = $this->pictureRoom($run, $side);
            $written = AiRunPictureStore::put($disk, $run, $side, $pictures, $room);
            $saved = $written !== [] && $this->appendPictures($run, $written);
        } catch (Throwable $exception) {
            report($exception);
        }

        if (! $saved) {
            AiRunPictureStore::deleteAll($written);

            return;
        }

        $this->deleteOnRollBack($written);
    }

    /**
     * How many more pictures the run takes on this side: none when its row is not there to name them.
     */
    private function pictureRoom(int|string $run, string $side): int
    {
        $room = 0;

        $this->write(self::RUNS, static function () use ($run, $side, &$room): void {
            $row = AiRun::query()->find($run);

            if ($row === null) {
                return;
            }

            $held = array_filter($row->storedPictures(), static fn (array $picture): bool => $picture['side'] === $side);
            $room = AiRunPictureStore::maxCount() - count($held);
        }, [
            'run' => $run,
        ]);

        return $room;
    }

    /**
     * Add the entries to those the row holds, and say whether they were saved.
     *
     * @param  list<AiRunPictureEntry>  $written
     */
    private function appendPictures(int|string $run, array $written): bool
    {
        $found = false;

        $saved = $this->write(self::RUNS, static function () use ($run, $written, &$found): void {
            // Locked, since the prune rewrites the same column.
            $row = AiRun::query()->lockForUpdate()->find($run);

            if ($row === null) {
                return;
            }

            $found = $row->fill([
                'pictures' => [...$row->storedPictures(), ...$written],
            ])->save();
        }, [
            'run' => $run,
        ]);

        return $saved && $found;
    }

    /**
     * Delete the files if the host's transaction rolls back. `DB::afterRollBack()` alone registers on the
     * innermost level, and Laravel drops the callbacks of a savepoint that committed before an outer rollback,
     * so every open level gets one; deleting twice is harmless.
     *
     * @param  list<AiRunPictureEntry>  $written
     */
    private function deleteOnRollBack(array $written): void
    {
        foreach ($this->openTransactions() as $transaction) {
            $transaction->addCallbackForRollback(static fn () => AiRunPictureStore::deleteAll($written));
        }
    }

    /**
     * Delete the files once the row's removal is committed, at once when no transaction holds it.
     *
     * @param  list<AiRunPictureEntry>  $pictures
     */
    private function deleteOnCommit(array $pictures): void
    {
        $delete = static fn () => AiRunPictureStore::deleteAll($pictures);
        $transaction = $this->openTransactions()->last();

        if ($transaction === null) {
            $delete();

            return;
        }

        $transaction->addCallback($delete);
    }

    /**
     * The open transaction levels of the log's own connection, outermost first. `DB::afterCommit()` and
     * `DB::afterRollBack()` take the innermost level of whichever connection, which need not be the row's.
     *
     * @return SupportCollection<int, DatabaseTransactionRecord>
     */
    private function openTransactions(): SupportCollection
    {
        $connection = DB::connection()->getName();

        /** @var DatabaseTransactionsManager $transactions */
        $transactions = app('db.transactions');

        // Not getPendingTransactions(): under RefreshDatabase that holds the test's own wrapping transaction.
        return $transactions->callbackApplicableTransactions()
            ->filter(static fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection
                === $connection)
            ->values();
    }

    /**
     * The columns a run carries however it opens: who asked, what for, and the masked bodies.
     *
     * @return array<string, mixed>
     */
    private function opening(AiRunStart $start, bool $keeps): array
    {
        $masker = SecretMasker::fromConfig();

        return [
            'team_id' => $this->meta('team_id', $start->teamId),
            'subject_type' => $this->meta('subject_type', $start->subjectType),
            'subject_id' => $this->meta('subject_id', $start->subjectId),
            'feature' => $this->feature($start),
            'source' => $start->source,
            'prompt_hash' => $this->meta('prompt_hash', $start->promptHash),
            ...$this->laterColumn('settings_hash', $start->settingsHash),
            ...$this->laterColumn('started_by', $start->startedBy),
            'model' => $this->meta('model', $start->model),
            'instructions' => $this->body($masker, $start->instructions),
            'input' => $this->text($masker, $keeps, $start->input),
            'context' => $keeps ? $this->body($masker, $start->context) : [],
            'tools' => $this->storable($start->tools, PHP_INT_MAX),
        ];
    }

    /**
     * The feature as its column holds it, which is also the name the application's rule is asked with: a run
     * another process opened offers no other.
     */
    private function feature(AiRunStart $start): string
    {
        return (string) $this->meta('feature', $start->feature);
    }

    /**
     * Whether the application lets the log keep the texts of a feature. Only a true keeps them: a throw is
     * reported and, like any other answer, stores none.
     */
    private function keepsTexts(string $feature): bool
    {
        $keeper = MagicStarter::aiRunTextsKeeper();

        if ($keeper === null) {
            return true;
        }

        try {
            return $keeper($feature) === true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * {@see self::keepsTexts()} for an open run, whose row is read once when this process did not open it.
     */
    private function keepsTextsOf(int|string $run): bool
    {
        if (isset($this->keptTexts[$run])) {
            return $this->keptTexts[$run];
        }

        if (MagicStarter::aiRunTextsKeeper() === null) {
            return true;
        }

        $feature = $this->storedFeature($run);

        if ($feature === null) {
            return false;
        }

        $keeps = $this->keepsTexts($feature);
        $this->remember($run, $keeps);

        return $keeps;
    }

    /**
     * The `feature` on the run's row, or null when it cannot be read. In a transaction of its own for the
     * reason {@see self::write()} has one.
     */
    private function storedFeature(int|string $run): ?string
    {
        if (! $this->tableExists(self::RUNS)) {
            return null;
        }

        try {
            return DB::transaction(static fn (): ?string => AiRun::query()->whereKey($run)->value('feature'));
        } catch (PDOException $exception) {
            Log::error('The feature of an AI run could not be read; its texts are not stored.', [
                'run' => $run,
                'table' => self::RUNS,
                'exception' => $this->rootMessage($exception),
            ]);

            return null;
        }
    }

    private function remember(int|string $run, bool $keeps): void
    {
        // Taken out first, so a key a rolled-back insert gave away counts as new.
        unset($this->keptTexts[$run]);

        if (MagicStarter::aiRunTextsKeeper() === null) {
            return;
        }

        $this->keptTexts[$run] = $keeps;

        // Not array_shift(), which would renumber integer keys.
        if (count($this->keptTexts) > self::REMEMBERED_RUNS) {
            unset($this->keptTexts[array_key_first($this->keptTexts)]);
        }
    }

    /**
     * A column that came with a migration of its own as a column to write, or nothing for a run without the
     * value and for an application that has not run that migration yet, whose runs are recorded without it.
     *
     * @return array<string, string|null>
     */
    private function laterColumn(string $column, int|string|null $value): array
    {
        if ($value === null || ! $this->columnExists($column)) {
            return [];
        }

        return [
            $column => $this->meta($column, $value),
        ];
    }

    /**
     * Write one run row and answer its key, or null when nothing was written.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function insert(array $attributes): int|string|null
    {
        $run = new AiRun;

        $written = $this->write(self::RUNS, static fn (): bool => $run->fill($attributes)->save(), [
            'feature' => $attributes['feature'],
        ]);

        if (! $written) {
            return null;
        }

        /** @var int|string $key */
        $key = $run->getKey();

        return $key;
    }

    /**
     * @param  list<array{name: string, arguments: mixed, result: mixed}>  $calls
     * @return list<array{name: string, arguments: mixed, result: mixed}>
     */
    private function toolCalls(SecretMasker $masker, bool $keeps, array $calls): array
    {
        return array_map(fn (array $call): array => [
            'name' => $this->scrub($call['name']),
            'arguments' => $this->text($masker, $keeps, $call['arguments']),
            'result' => $this->text($masker, $keeps, $call['result']),
        ], $calls);
    }

    /**
     * A metadata value as its column can hold it, or null.
     */
    private function meta(string $column, int|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_substr($this->scrub((string) $value), 0, self::WIDTHS[$column], 'UTF-8');
    }

    /**
     * A body that may hold personal text: itself, or {@see self::MASKED_TEXT} when its run keeps none.
     */
    private function text(SecretMasker $masker, bool $keeps, mixed $body): mixed
    {
        return $keeps || $body === null ? $this->body($masker, $body) : self::MASKED_TEXT;
    }

    /**
     * Make a body storable, mask it, then cap each string in it.
     */
    private function body(SecretMasker $masker, mixed $body): mixed
    {
        $max = $this->maxBodyBytes();

        $masked = $masker->mask($this->storable($body, $max + self::MASK_LOOKAHEAD_BYTES));

        if (is_string($masked)) {
            return $this->cap($masked, $max);
        }

        if (is_array($masked)) {
            array_walk_recursive($masked, function (mixed &$value) use ($max): void {
                if (is_string($value)) {
                    $value = $this->cap($value, $max);
                }
            });
        }

        return $masked;
    }

    /**
     * A value the JSON casts and every driver accept, each string at most `$bytes` long.
     *
     * An object goes through its JSON form, so a `JsonSerializable` keeps the
     * shape it chose; a value even that cannot encode becomes null.
     */
    private function storable(mixed $value, int $bytes): mixed
    {
        if (is_string($value)) {
            return $this->scrub($this->precut($value, $bytes));
        }

        if (is_float($value)) {
            return is_finite($value) ? $value : null;
        }

        if (is_object($value)) {
            $json = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

            $value = $json === false ? null : json_decode($json, true);
        }

        if (! is_array($value)) {
            return $value;
        }

        $clean = [];

        foreach ($value as $key => $item) {
            $clean[is_string($key) ? $this->scrub($key) : $key] = $this->storable($item, $bytes);
        }

        return $clean;
    }

    /**
     * Valid UTF-8 with no NUL byte, which PostgreSQL refuses in text and JSON.
     */
    private function scrub(string $text): string
    {
        return str_replace("\0", '', mb_scrub($text, 'UTF-8'));
    }

    /**
     * Cut a string too long to mask cheaply, saying how much went.
     */
    private function precut(string $text, int $bytes): string
    {
        if (strlen($text) <= $bytes) {
            return $text;
        }

        $kept = mb_strcut($text, 0, $bytes, 'UTF-8');

        return $kept . sprintf(self::PRECUT_TRUNCATED, strlen($text) - strlen($kept));
    }

    /**
     * Cut a masked string to the cap on a character boundary. A string the
     * pre-cut already shortened carries its marker at the end, and that count
     * is added to this one, so the marker always says how much of the original
     * is missing.
     */
    private function cap(string $text, int $max): string
    {
        if (strlen($text) <= $max) {
            return $text;
        }

        $carried = 0;

        if (preg_match(self::TRUNCATED_TAIL, $text, $tail) === 1) {
            $carried = (int) $tail[1];
            $text = substr($text, 0, -strlen($tail[0]));
        }

        $kept = mb_strcut($text, 0, $max, 'UTF-8');

        return $kept . sprintf(self::TRUNCATED, strlen($text) - strlen($kept) + $carried);
    }

    /**
     * Read with a code default, so a published `ai_runs` block that leaves the
     * key out does not cut every body down to a marker.
     */
    private function maxBodyBytes(): int
    {
        return (int) config('magic-starter.ai_runs.max_body_bytes', self::DEFAULT_MAX_BODY_BYTES);
    }

    /**
     * Run one write inside its own savepoint, never past it.
     *
     * @param  Closure(): mixed  $write
     * @param  array<string, mixed>  $context  What identifies the row in the error line.
     * @return bool Whether the write ran to completion.
     */
    private function write(string $table, Closure $write, array $context): bool
    {
        if (! $this->tableExists($table)) {
            return false;
        }

        try {
            DB::transaction($write);
        } catch (PDOException|JsonEncodingException $exception) {
            Log::error('An AI run row could not be written; the call continues.', [
                ...$context,
                'table' => $table,
                'exception' => $this->rootMessage($exception),
            ]);

            return false;
        }

        return true;
    }

    /**
     * The innermost message: the PDO one rather than a {@see QueryException}'s,
     * which repeats the SQL with every bound body.
     */
    private function rootMessage(Throwable $exception): string
    {
        while ($exception->getPrevious() !== null) {
            $exception = $exception->getPrevious();
        }

        return $exception->getMessage();
    }

    /**
     * Whether `ai_runs` has the column, asked under the terms of {@see self::tableExists()}: only a column
     * that exists is remembered, a missing one is warned about once, and a check that fails never throws.
     */
    private function columnExists(string $column): bool
    {
        $seen = self::RUNS . '.' . $column;

        if (isset($this->seenTables[$seen])) {
            return true;
        }

        if (! $this->tableExists(self::RUNS)) {
            return false;
        }

        try {
            $exists = Schema::hasColumn(self::RUNS, $column);
        } catch (PDOException $exception) {
            Log::error("The AI run {$column} column could not be checked; the run is recorded without it.", [
                'table' => self::RUNS,
                'exception' => $this->rootMessage($exception),
            ]);

            return false;
        }

        if ($exists) {
            $this->seenTables[$seen] = true;

            return true;
        }

        if (! isset(self::$warnedMissingTables[$seen])) {
            self::$warnedMissingTables[$seen] = true;

            Log::warning("The ai_runs.{$column} column is missing; AI runs are recorded without it.", [
                'reason' => "ai_runs_{$column}_missing",
                'table' => self::RUNS,
            ]);
        }

        return false;
    }

    private function tableExists(string $table): bool
    {
        if (isset($this->seenTables[$table])) {
            return true;
        }

        // The first check on a fresh worker is a query too: a dead connection answers "not
        // recorded", never an exception into the host's call. Nothing is remembered, so the
        // next call asks again.
        try {
            $exists = Schema::hasTable($table);
        } catch (PDOException $exception) {
            Log::error('The AI run tables could not be checked; the call continues.', [
                'table' => $table,
                'exception' => $this->rootMessage($exception),
            ]);

            return false;
        }

        if ($exists) {
            $this->seenTables[$table] = true;

            return true;
        }

        if (! isset(self::$warnedMissingTables[$table])) {
            self::$warnedMissingTables[$table] = true;

            Log::warning("The {$table} table is missing; AI runs are not fully recorded.", [
                'reason' => 'ai_runs_table_missing',
                'table' => $table,
            ]);
        }

        return false;
    }
}
