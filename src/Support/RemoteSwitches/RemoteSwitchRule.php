<?php

namespace AnilcanCakir\MagicStarter\Support\RemoteSwitches;

use AnilcanCakir\MagicStarter\Enums\ClientPlatform;
use AnilcanCakir\MagicStarter\Enums\RemoteSwitchState;

/**
 * Whom a switch is off for, and why: the value the row, the shared cache and the history carry.
 *
 * Built through {@see self::fromArray()}, which puts platforms and reasons in one fixed order, so
 * two rules that mean the same compare as equal whatever order a form or a JSON column gave.
 */
final readonly class RemoteSwitchRule
{
    /**
     * @param  list<ClientPlatform>  $platforms
     * @param  array<string, string>  $reason  What the person is told, by locale.
     */
    private function __construct(
        public RemoteSwitchState $state,
        public array $platforms,
        public ?int $minBuild,
        public ?int $maxBuild,
        public array $reason,
    ) {}

    /**
     * @param  array<string, mixed>  $rule  The shape {@see self::toArray()} answers; every key but `state`
     *                                      may be missing.
     */
    public static function fromArray(array $rule): self
    {
        $platforms = $rule['platforms'] ?? [];
        $reason = $rule['reason'] ?? [];
        ksort($reason);

        return new self(
            state: RemoteSwitchState::from($rule['state']),
            platforms: array_values(array_filter(
                ClientPlatform::cases(),
                static fn (ClientPlatform $platform): bool => in_array($platform->value, $platforms, true),
            )),
            minBuild: $rule['min_build'] ?? null,
            maxBuild: $rule['max_build'] ?? null,
            reason: $reason,
        );
    }

    /**
     * @return array{
     *     state: string,
     *     platforms: list<string>|null,
     *     min_build: int|null,
     *     max_build: int|null,
     *     reason: array<string, string>|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'state' => $this->state->value,
            'platforms' => array_column($this->platforms, 'value') ?: null,
            'min_build' => $this->minBuild,
            'max_build' => $this->maxBuild,
            'reason' => $this->reason ?: null,
        ];
    }

    /**
     * The same for two rules that mean the same, so an editor can tell whether the stored one changed.
     */
    public function hash(): string
    {
        return hash('sha256', json_encode($this->toArray(), JSON_THROW_ON_ERROR));
    }

    /**
     * Whether the switch is off for the caller. What the caller claims only ever narrows a platform rule.
     */
    public function isOffFor(?ClientContext $client): bool
    {
        return match ($this->state) {
            RemoteSwitchState::ON => false,
            RemoteSwitchState::OFF => true,
            RemoteSwitchState::OFF_FOR_PLATFORMS => $client !== null
                && in_array($client->platform, $this->platforms, true)
                && $this->coversBuild($client->build),
        };
    }

    /**
     * The reason in the locale, else in the default locale, else null.
     */
    public function message(string $locale): ?string
    {
        return $this->reason[$locale]
            ?? $this->reason[(string) config('magic-starter.defaults.locale')]
            ?? null;
    }

    /**
     * Without a range every build is covered, and so is a caller that names none.
     */
    private function coversBuild(?int $build): bool
    {
        if ($this->minBuild === null && $this->maxBuild === null) {
            return true;
        }

        return $build !== null
            && ($this->minBuild === null || $build >= $this->minBuild)
            && ($this->maxBuild === null || $build <= $this->maxBuild);
    }
}
