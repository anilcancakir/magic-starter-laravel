<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Schemas;

use AnilcanCakir\MagicStarter\Enums\AnnouncementAudience;
use AnilcanCakir\MagicStarter\Enums\AnnouncementPlatform;
use AnilcanCakir\MagicStarter\Enums\AnnouncementSeverity;
use AnilcanCakir\MagicStarter\Models\Announcement;
use AnilcanCakir\MagicStarter\Support\AnnouncementAudiences;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;

/**
 * The announcement form: the text per locale, who sees it, the window, and who wrote and changed it.
 *
 * The enum fields take plain arrays of translated options, since the enums carry no Filament
 * interface (Filament is optional).
 */
class AnnouncementForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                ...static::localisedInputs(
                    'title',
                    static fn (string $statePath): TextInput => TextInput::make($statePath)
                        ->maxLength(Announcement::TITLE_MAX_LENGTH),
                ),
                ...static::localisedInputs(
                    'body',
                    static fn (string $statePath): Textarea => Textarea::make($statePath)
                        ->rows(4)
                        ->maxLength(Announcement::BODY_MAX_LENGTH),
                ),
                Select::make('severity')
                    ->label(__('magic-starter::admin_misc.announcements.fields.severity'))
                    ->options(static::options(AnnouncementSeverity::cases()))
                    ->default(AnnouncementSeverity::INFO->value)
                    ->required(),
                Select::make('audience')
                    ->label(__('magic-starter::admin_misc.announcements.fields.audience'))
                    ->options(static fn (): array => AnnouncementAudiences::options())
                    ->default(AnnouncementAudience::EVERYONE->value)
                    ->required(),
                DateTimePicker::make('starts_at')
                    ->label(__('magic-starter::admin_misc.announcements.fields.starts_at'))
                    ->seconds(false)
                    ->required(),
                DateTimePicker::make('ends_at')
                    ->label(__('magic-starter::admin_misc.announcements.fields.ends_at'))
                    ->seconds(false)
                    ->after('starts_at')
                    ->required(),
                CheckboxList::make('platforms')
                    ->label(__('magic-starter::admin_misc.announcements.fields.platforms'))
                    ->helperText(__('magic-starter::admin_misc.announcements.fields.platforms_help'))
                    ->options(static::options(AnnouncementPlatform::cases())),
                Toggle::make('dismissible')
                    ->label(__('magic-starter::admin_misc.announcements.fields.dismissible'))
                    ->default(true),
                static::trace('created_by')
                    ->state(static fn (?Announcement $record): mixed => $record?->creator?->getAttribute('name')),
                static::trace('created_at')
                    ->state(static fn (?Announcement $record): ?Carbon => $record?->created_at)
                    ->dateTime(),
                static::trace('updated_by')
                    ->state(static fn (?Announcement $record): mixed => $record?->updater?->getAttribute('name')),
                static::trace('updated_at')
                    ->state(static fn (?Announcement $record): ?Carbon => $record?->updated_at)
                    ->dateTime(),
            ]);
    }

    /**
     * Translated options keyed by the stored value.
     *
     * @param  list<AnnouncementSeverity|AnnouncementPlatform>  $cases
     * @return array<string, string>
     */
    protected static function options(array $cases): array
    {
        return collect($cases)
            ->mapWithKeys(static fn (AnnouncementSeverity|AnnouncementPlatform $case): array => [
                $case->value => $case->label(),
            ])
            ->all();
    }

    /**
     * One input per supported locale, the default locale required.
     *
     * @param  Closure(string): (TextInput|Textarea)  $input  Builds the bare input for a state path.
     * @return list<TextInput|Textarea>
     */
    protected static function localisedInputs(string $field, Closure $input): array
    {
        $defaultLocale = (string) config('magic-starter.defaults.locale');

        return collect((array) config('magic-starter.supported_locales'))
            ->map(static fn (string $locale): TextInput|Textarea => $input($field . '.' . $locale)
                ->label(__('magic-starter::admin_misc.announcements.fields.' . $field, [
                    'locale' => mb_strtoupper($locale),
                ]))
                ->required($locale === $defaultLocale))
            ->values()
            ->all();
    }

    /**
     * A read-only fact about who wrote or changed a stored notice, and when.
     */
    protected static function trace(string $name): TextEntry
    {
        return TextEntry::make($name)
            ->label(__('magic-starter::admin_misc.announcements.fields.' . $name))
            ->placeholder('-')
            ->hiddenOn('create');
    }
}
