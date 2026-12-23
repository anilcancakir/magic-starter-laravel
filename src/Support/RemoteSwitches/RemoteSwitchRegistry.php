<?php

namespace AnilcanCakir\MagicStarter\Support\RemoteSwitches;

use InvalidArgumentException;

/**
 * Every switch the host registered, keyed by the host's own name for the capability.
 *
 * Bound as a singleton and filled once at boot. A registration mistake throws from
 * {@see self::define()}, so it fails the host's boot and its tests rather than a request.
 */
final class RemoteSwitchRegistry
{
    /** The width of the `remote_switches.key` column; a longer key could never be stored. */
    private const MAX_KEY_LENGTH = 100;

    /** @var array<string, RemoteSwitchDefinition> */
    private array $definitions = [];

    /**
     * @param  string  $key  The name routes and rows carry, up to 100 characters and without a comma,
     *                       which separates middleware parameters.
     * @param  bool  $failClosed  What a failed read answers for this switch: true means off.
     *
     * @throws InvalidArgumentException When the key is blank, too long, taken or carries a comma.
     */
    public function define(string $key, string $label, bool $failClosed): void
    {
        if (trim($key) === '' || strlen($key) > self::MAX_KEY_LENGTH || str_contains($key, ',')) {
            throw new InvalidArgumentException(
                "The remote switch key [{$key}] must be 1 to " . self::MAX_KEY_LENGTH . ' characters without a comma.',
            );
        }

        if (isset($this->definitions[$key])) {
            throw new InvalidArgumentException("The remote switch [{$key}] is already defined.");
        }

        $this->definitions[$key] = new RemoteSwitchDefinition($key, $label, $failClosed);
    }

    /**
     * @throws InvalidArgumentException When no switch is defined under the key.
     */
    public function get(string $key): RemoteSwitchDefinition
    {
        return $this->find($key)
            ?? throw new InvalidArgumentException("No remote switch is defined as [{$key}].");
    }

    /**
     * The switch defined under the key, or null when the host registers none.
     */
    public function find(string $key): ?RemoteSwitchDefinition
    {
        return $this->definitions[$key] ?? null;
    }

    /**
     * @return array<string, RemoteSwitchDefinition> In definition order.
     */
    public function all(): array
    {
        return $this->definitions;
    }
}
