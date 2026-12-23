<?php

namespace AnilcanCakir\MagicStarter\Filament\Actions;

use AnilcanCakir\MagicStarter\Contracts\UpdatesMinimumBuilds;
use AnilcanCakir\MagicStarter\Enums\ReleasePlatform;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Support\ReleaseFeed;
use Filament\Actions\Action;
use Filament\Facades\Filament;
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
            ->fillForm(static fn (): array => ReleaseFeed::minimumBuilds())
            ->schema(static fn (): array => static::inputs())
            ->action(function (Action $action, array $data): void {
                $actor = Filament::auth()->user() ?? throw new AuthenticationException;

                ContractAction::run(
                    $action,
                    static fn () => app(UpdatesMinimumBuilds::class)->update($actor, $data),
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
}
