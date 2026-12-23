<?php

namespace AnilcanCakir\MagicStarter\Filament\Actions;

use AnilcanCakir\MagicStarter\Contracts\UpdatesMinimumBuilds;
use AnilcanCakir\MagicStarter\Enums\ReleasePlatform;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Support\ReleaseFeed;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\AuthenticationException;

/**
 * "Minimum supported build" beside the release list: the lowest iOS and Android build
 * the app still supports, opened on the values clients read now, each with the latest
 * published build it may not exceed.
 *
 * Writes leave through {@see UpdatesMinimumBuilds}, so its refusal reaches staff as a
 * danger notification and the form stays open.
 */
class MinimumBuildsAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'minimumBuilds';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $key = 'magic-starter::admin_misc.releases.minimum_builds';

        $this
            ->label(__("{$key}.label"))
            ->icon(Heroicon::OutlinedDevicePhoneMobile)
            ->color('gray')
            ->modalHeading(__("{$key}.heading"))
            ->modalDescription(__("{$key}.description"))
            ->successNotificationTitle(__("{$key}.success"))
            ->fillForm(static function (): array {
                $current = ReleaseFeed::minimumBuilds();

                return [
                    ...$current,
                    'opened' => $current,
                ];
            })
            ->schema(static fn (): array => [
                ...static::inputs(),
                ...static::openedValues(),
            ])
            ->action(function (Action $action, array $data): void {
                $actor = Filament::auth()->user() ?? throw new AuthenticationException;
                $changed = static::changedValues($data);

                ContractAction::run(
                    $action,
                    static fn () => app(UpdatesMinimumBuilds::class)->update($actor, $changed),
                    'release.minimum_builds_updated',
                    null,
                );
            });
    }

    /**
     * One input per platform, its hint naming the latest published build.
     *
     * @return list<TextInput>
     */
    protected static function inputs(): array
    {
        $latest = ReleaseFeed::latestBuilds();

        return array_map(
            static fn (ReleasePlatform $platform): TextInput => TextInput::make($platform->value)
                ->label($platform->label())
                ->helperText($latest[$platform->value] === null
                    ? __('magic-starter::admin_misc.releases.minimum_builds.no_published_build')
                    : __('magic-starter::admin_misc.releases.minimum_builds.latest', [
                        'build' => $latest[$platform->value],
                    ]))
                ->numeric()
                ->minValue(1)
                ->maxValue(2147483647),
            ReleasePlatform::cases(),
        );
    }

    /**
     * The values the form opened on, carried along to tell what the person changed.
     *
     * @return list<Hidden>
     */
    protected static function openedValues(): array
    {
        return array_map(
            static fn (ReleasePlatform $platform): Hidden => Hidden::make('opened.' . $platform->value),
            ReleasePlatform::cases(),
        );
    }

    /**
     * The platforms whose value differs from the one the form opened on.
     *
     * Only these are written: sending the others would put back what someone else changed
     * since the form opened. Compared as strings, because an input hands back a float or a
     * string for the integer it was filled with.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected static function changedValues(array $data): array
    {
        $changed = [];

        foreach (ReleasePlatform::cases() as $platform) {
            $key = $platform->value;

            if ((string) $data[$key] !== (string) $data['opened'][$key]) {
                $changed[$key] = $data[$key];
            }
        }

        return $changed;
    }
}
