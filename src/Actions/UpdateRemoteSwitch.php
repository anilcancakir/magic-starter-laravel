<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\UpdatesRemoteSwitches;
use AnilcanCakir\MagicStarter\Enums\ClientPlatform;
use AnilcanCakir\MagicStarter\Enums\RemoteSwitchState;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use AnilcanCakir\MagicStarter\Models\RemoteSwitchChange;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\ClientContext;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Default remote switch update action.
 *
 * Platforms and builds are refused on any state but `off_for_platforms` instead of being
 * dropped: a caller that sent them with `off` meant a narrower rule than the one it would get.
 * Turning a switch on clears its rule and its reason. Saving the state a switch already has
 * writes nothing.
 */
class UpdateRemoteSwitch implements UpdatesRemoteSwitches
{
    /**
     * The longest reason a locale accepts, in characters.
     */
    public const MAX_REASON_LENGTH = 500;

    public function __construct(
        private readonly RemoteSwitchRegistry $registry,
    ) {}

    /**
     * Validate and store the whole state of one switch, replacing the previous one.
     *
     * @param  Authenticatable  $actor  The staff user making the change.
     * @param  array<string, mixed>  $input  The switch `key`, its `state`, and the rule and `reason` that go with it.
     * @return RemoteSwitch The stored switch.
     *
     * @throws ValidationException
     */
    public function update(Authenticatable $actor, array $input): RemoteSwitch
    {
        // 1. A key nobody registered guards nothing, so changing it would only look like a change.
        $key = is_string($input['key'] ?? null) ? $input['key'] : '';

        if ($this->registry->find($key) === null) {
            throw ValidationException::withMessages([
                'key' => Lang::get('magic-starter::admin_switches.refusals.unknown_key', ['key' => $key]),
            ]);
        }

        $rule = $this->rule($input);

        return DB::transaction(static function () use ($actor, $key, $rule): RemoteSwitch {
            // 2. Lock the row, created as `on` for a switch nobody touched, so two staff changing the
            //    same switch are applied, and recorded, one after the other.
            RemoteSwitch::query()->firstOrCreate(['key' => $key], ['state' => RemoteSwitchState::ON]);

            $switch = RemoteSwitch::query()->where('key', $key)->lockForUpdate()->firstOrFail();
            $old = $switch->rule()->toArray();
            $new = $rule->toArray();

            if ($old === $new) {
                return $switch;
            }

            // 3. The change and its history land together.
            $switch->update($new);

            RemoteSwitchChange::query()->create([
                'key' => $key,
                'changed_by' => $actor->getAuthIdentifier(),
                'old_state' => $old,
                'new_state' => $new,
            ]);

            return $switch;
        });
    }

    /**
     * The state may arrive as a string or as an enum instance, because a panel select hands over either.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    private function rule(array $input): RemoteSwitchRule
    {
        $state = $input['state'] ?? null;
        $state = is_string($state) ? RemoteSwitchState::tryFrom($state) : $state;
        $byPlatform = $state === RemoteSwitchState::OFF_FOR_PLATFORMS;
        $locales = implode(',', (array) config('magic-starter.supported_locales'));

        $validated = Validator::make($input, [
            'state' => ['required', Rule::enum(RemoteSwitchState::class)],
            'platforms' => [
                Rule::requiredIf($byPlatform),
                Rule::prohibitedIf(! $byPlatform),
                'nullable',
                'array',
                'list',
            ],
            'platforms.*' => ['required', 'distinct', Rule::enum(ClientPlatform::class)],
            'min_build' => $this->buildRules($byPlatform),
            'max_build' => [
                ...$this->buildRules($byPlatform),
                ...(isset($input['min_build']) ? ['gte:min_build'] : []),
            ],
            'reason' => ['nullable', 'array:' . $locales],
            'reason.*' => ['nullable', 'string', 'max:' . self::MAX_REASON_LENGTH],
        ])->validate();

        return RemoteSwitchRule::fromArray([
            'state' => $state->value,
            'platforms' => array_map(
                static fn (ClientPlatform|string $platform): string => $platform instanceof ClientPlatform
                    ? $platform->value
                    : $platform,
                $validated['platforms'] ?? [],
            ),
            'min_build' => isset($validated['min_build']) ? (int) $validated['min_build'] : null,
            'max_build' => isset($validated['max_build']) ? (int) $validated['max_build'] : null,
            'reason' => $state === RemoteSwitchState::ON
                ? []
                : array_filter($validated['reason'] ?? [], static fn (?string $text): bool => filled($text)),
        ]);
    }

    /**
     * @return list<mixed>
     */
    private function buildRules(bool $byPlatform): array
    {
        return [
            Rule::prohibitedIf(! $byPlatform),
            'nullable',
            'integer',
            'min:1',
            'max:' . ClientContext::MAX_BUILD,
        ];
    }
}
