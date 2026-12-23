<?php

namespace AnilcanCakir\MagicStarter\Support\RemoteSwitches;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;
use TypeError;
use ValueError;

/**
 * Answers whether a registered capability is on for a caller.
 *
 * Only a registered key is ever judged: a stored row whose key the host no longer registers is
 * ignored, and asking for an unregistered key throws. A registered switch without a row is on.
 * With the remote-switches feature off every switch is on and nothing is read.
 *
 * The rows of the registered keys are read as one map through the shared cache under
 * {@see RemoteSwitch::CACHE_KEY}, which the model forgets on every save once the write has
 * committed. A map that lacks a registered key was cached by an older release and is read again.
 * There is deliberately no
 * instance or static memo on top: an Octane or queue worker would keep serving a switch as on
 * after staff turned it off. The map expires after {@see self::CACHE_TTL_SECONDS} as well: a
 * reader that read the rows before a commit can cache them just after the commit's forget, and
 * the expiry bounds how long that lost race can serve the old state.
 *
 * The read runs in its own transaction, a savepoint when the host already has one open, so a
 * failed read on PostgreSQL does not abort the host's transaction. While the host has one open the
 * cache is neither read nor written: the database store queries on the same connection, so its
 * failure would abort the transaction, and rows of a save that rolls back would stay cached.
 *
 * Failure mode: when the read fails for any reason (a missing table, a lost connection, a cache
 * store that is down), each switch answers its own `failClosed` and one warning is logged per
 * process. Unlike the AI prompt overrides this is not limited to database failures, because
 * `failClosed` is the host's answer to exactly that question. A single row that cannot be judged,
 * such as one with an unknown state, answers its own `failClosed` and leaves the others alone.
 */
final class RemoteSwitches
{
    /** How long the cached map lives at most, however a write reaches the database. */
    public const CACHE_TTL_SECONDS = 60;

    /** Whether this process already warned that the switches could not be read. */
    private static bool $warnedUnreadable = false;

    public function __construct(
        private readonly RemoteSwitchRegistry $registry,
    ) {}

    /**
     * @param  ClientContext|null  $client  Null judges the caller by the all-clients rule only.
     *
     * @throws InvalidArgumentException When no switch is defined under the key.
     */
    public function isOn(string $key, ?ClientContext $client): bool
    {
        return $this->off($key, $client) === null;
    }

    /**
     * The refusal the caller should get, or null while the switch is on for them.
     *
     * @throws InvalidArgumentException When no switch is defined under the key.
     */
    public function off(string $key, ?ClientContext $client): ?SwitchedOff
    {
        $definition = $this->registry->get($key);

        if (! Features::hasRemoteSwitchFeatures()) {
            return null;
        }

        return $this->judge($definition, $this->rules(), $client);
    }

    /**
     * Every registered switch that is off for the caller, in definition order, ready to answer from
     * an endpoint: `GET settings` sends this list as `switches`. `message` is in the current locale
     * and null without a reason. The list differs per caller, so no shared cache may hold it.
     *
     * @param  ClientContext|null  $client  Null lists by the all-clients rule only.
     * @return list<array{key: string, message: string|null}>
     */
    public function offFor(?ClientContext $client): array
    {
        $definitions = $this->registry->all();

        if ($definitions === [] || ! Features::hasRemoteSwitchFeatures()) {
            return [];
        }

        $rules = $this->rules();

        $off = array_filter(array_map(
            fn (RemoteSwitchDefinition $definition): ?SwitchedOff => $this->judge($definition, $rules, $client),
            $definitions,
        ));

        return array_values(array_map(
            static fn (SwitchedOff $switch): array => [
                'key' => $switch->key,
                'message' => $switch->message,
            ],
            $off,
        ));
    }

    /**
     * @param  array<array-key, array<string, mixed>|null>|null  $rules  Null when the read failed.
     */
    private function judge(RemoteSwitchDefinition $definition, ?array $rules, ?ClientContext $client): ?SwitchedOff
    {
        if ($rules === null) {
            return $definition->failClosed ? new SwitchedOff($definition->key, null) : null;
        }

        if (! isset($rules[$definition->key])) {
            return null;
        }

        try {
            $rule = RemoteSwitchRule::fromArray($rules[$definition->key]);

            return $rule->isOffFor($client)
                ? new SwitchedOff($definition->key, $rule->message(App::getLocale()))
                : null;
        } catch (ValueError|TypeError $error) {
            $this->warnUnreadable($error);

            return $this->judge($definition, null, $client);
        }
    }

    /**
     * What is stored for every registered switch, null for one without a row, or null when the read failed.
     *
     * @return array<array-key, array<string, mixed>|null>|null
     */
    private function rules(): ?array
    {
        try {
            if (DB::transactionLevel() > 0) {
                return $this->readRules();
            }

            $rules = Cache::get(RemoteSwitch::CACHE_KEY);

            if (is_array($rules) && array_diff_key($this->registry->all(), $rules) === []) {
                return $rules;
            }

            $rules = $this->readRules();
            Cache::put(RemoteSwitch::CACHE_KEY, $rules, self::CACHE_TTL_SECONDS);

            return $rules;
        } catch (Throwable $exception) {
            $this->warnUnreadable($exception);

            return null;
        }
    }

    /**
     * The state is left as the row has it, so an unknown one is refused where its switch is judged.
     *
     * @return array<array-key, array<string, mixed>|null>
     */
    private function readRules(): array
    {
        $keys = array_keys($this->registry->all());

        // PHP turns a numeric key into an integer, which PostgreSQL does not compare with text.
        $rows = DB::transaction(static fn () => RemoteSwitch::query()
            ->whereIn('key', array_map(strval(...), $keys))
            ->get());

        $stored = $rows->mapWithKeys(static fn (RemoteSwitch $switch): array => [
            $switch->key => [
                'state' => $switch->getRawOriginal('state'),
                'platforms' => $switch->platforms,
                'min_build' => $switch->min_build,
                'max_build' => $switch->max_build,
                'reason' => $switch->reason,
            ],
        ])->all();

        return array_replace(array_fill_keys($keys, null), $stored);
    }

    private function warnUnreadable(Throwable $exception): void
    {
        if (self::$warnedUnreadable) {
            return;
        }

        self::$warnedUnreadable = true;

        Log::warning('The remote switches could not be read; each unread one answers its registered default.', [
            'reason' => 'remote_switches_unreadable',
            'exception' => $exception->getMessage(),
        ]);
    }
}
