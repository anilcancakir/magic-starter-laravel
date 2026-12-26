<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AppReleases\Schemas;

use AnilcanCakir\MagicStarter\Actions\CreateAppRelease;
use AnilcanCakir\MagicStarter\Enums\ReleaseItemType;
use AnilcanCakir\MagicStarter\Enums\ReleaseStatus;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * The release form: the version, its status and dates, and the notes as a list of typed entries.
 *
 * The enum selects take plain arrays of translated options, since the enums carry no Filament
 * interface (Filament is optional). The Repeater keeps its default dehydration, which hands the
 * contract a list; the contract strips the locales left blank.
 *
 * The contract names a missing text by its list position, which the Repeater's own item keys do
 * not match, and the page shows such a refusal as a notification only. So the form requires the
 * same fields itself, through {@see CreateAppRelease::requiresEveryLocale()}, and Filament puts
 * the message beside the empty one before the contract is called.
 */
class AppReleaseForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('version')
                    ->label(__('magic-starter::admin_misc.releases.fields.version'))
                    ->placeholder('1.2.0')
                    ->required()
                    ->maxLength(32),
                Select::make('status')
                    ->label(__('magic-starter::admin_misc.releases.fields.status'))
                    ->options(static::options(ReleaseStatus::cases()))
                    ->default(ReleaseStatus::DRAFT->value)
                    ->required()
                    ->live(),
                DateTimePicker::make('published_at')
                    ->label(__('magic-starter::admin_misc.releases.fields.published_at')),
                TextInput::make('ios_build')
                    ->label(__('magic-starter::admin_misc.releases.fields.ios_build'))
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(2147483647),
                TextInput::make('android_build')
                    ->label(__('magic-starter::admin_misc.releases.fields.android_build'))
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(2147483647),
                Repeater::make('items')
                    ->label(__('magic-starter::admin_misc.releases.fields.items'))
                    ->schema([
                        Select::make('type')
                            ->label(__('magic-starter::admin_misc.releases.fields.type'))
                            ->options(static::options(ReleaseItemType::cases()))
                            ->required(),
                        ...static::textInputs(),
                    ])
                    ->minItems(1)
                    ->maxItems(50)
                    ->defaultItems(1)
                    ->reorderable()
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Translated select options keyed by the stored value.
     *
     * @param  list<ReleaseStatus|ReleaseItemType>  $cases
     * @return array<string, string>
     */
    protected static function options(array $cases): array
    {
        return collect($cases)
            ->mapWithKeys(static fn (ReleaseStatus|ReleaseItemType $case): array => [$case->value => $case->label()])
            ->all();
    }

    /**
     * One input per supported locale: the default one required, the others only while the chosen
     * status asks for every locale.
     *
     * @return list<TextInput>
     */
    protected static function textInputs(): array
    {
        $defaultLocale = (string) config('magic-starter.defaults.locale');

        return collect((array) config('magic-starter.supported_locales'))
            ->map(static fn (string $locale): TextInput => TextInput::make('text.' . $locale)
                ->label(__('magic-starter::admin_misc.releases.fields.text', [
                    'locale' => mb_strtoupper($locale),
                ]))
                ->required(static fn (Get $get): bool => $locale === $defaultLocale
                    || CreateAppRelease::requiresEveryLocale($get('../../status')))
                ->maxLength(500))
            ->values()
            ->all();
    }
}
