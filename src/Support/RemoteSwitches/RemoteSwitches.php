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

/**
 * Answers whether a registered capability is on for a caller.
 *
 * Only a registered key is ever judged: a stored row whose key the host no longer registers is
 * ignored, and asking for an unregistered key throws. A registered switch without a row is on.
 * With the remote-switches feature off every switch is on and nothing is read.
 *
 * The rows are read as one map through the shared cache under {@see RemoteSwitch::CACHE_KEY},
 * which the model forgets on every save once the write has committed. There is deliberately no
 * instance or static memo on top: an Octane or queue worker would keep serving a switch as on
 * after staff turned it off. The map expires after {@see self::CACHE_TTL_SECONDS} as well: a
 * reader that read the rows before a commit can cache them just after the commit's forget, and
 * the expiry bounds how long that lost race can serve the old state.
 *
 * The read runs in its own transaction, a savepoint when the host already has one open, so a
 * failed read on PostgreSQL does not abort the host's transaction.
 *
 * Failure mode: when the read fails for any reason (a missing table, a lost connection, a cache
 * store that is down), each switch answers its own `failClosed` and one warning is logged per
 * process. Unlike the AI prompt overrides this is not limited to database failures, because
 * `failClosed` is the host's answer to exactly that question.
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
     * @param  array<string, array<string, mixed>>|null  $rules  Null when the read failed.
     */
    private function judge(RemoteSwitchDefinition $definition, ?array $rules, ?ClientContext $client): ?SwitchedOff
    {
        if ($rules === null) {
            return $definition->failClosed ? new SwitchedOff($definition->key, null) : null;
        }

        if (! isset($rules[$definition->key])) {
            return null;
        }

        $rule = RemoteSwitchRule::fromArray($rules[$definition->key]);

        return $rule->isOffFor($client)
            ? new SwitchedOff($definition->key, $rule->message(App::getLocale()))
            : null;
    }

    /**
     * Every stored rule keyed by switch, or null when it cannot be read.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private function rules(): ?array
    {
        try {
            return Cache::remember(
                RemoteSwitch::CACHE_KEY,
                self::CACHE_TTL_SECONDS,
                static fn (): array => DB::transaction(static fn (): array => RemoteSwitch::query()
                    ->get()
                    ->mapWithKeys(static fn (RemoteSwitch $switch): array => [
                        $switch->key => $switch->rule()->toArray(),
                    ])
                    ->all()),
            );
        } catch (Throwable $exception) {
            if (! self::$warnedUnreadable) {
                self::$warnedUnreadable = true;

                Log::warning('The remote switches could not be read; each answers its registered default.', [
                    'reason' => 'remote_switches_unreadable',
                    'exception' => $exception->getMessage(),
                ]);
            }

            return null;
        }
    }
}
