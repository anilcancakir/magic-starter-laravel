<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\Announcements\RelationManagers;

use AnilcanCakir\MagicStarter\Enums\AnnouncementPlatform;
use AnilcanCakir\MagicStarter\Enums\AnnouncementSeverity;
use AnilcanCakir\MagicStarter\Models\AnnouncementChange;
use AnilcanCakir\MagicStarter\Support\AnnouncementAudiences;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Who changed one announcement, when, and what each change replaced. Read-only: a row is history.
 */
class ChangesRelationManager extends RelationManager
{
    /**
     * Sent by the edit page after a save, which left a row this table does not show yet.
     */
    public const ANNOUNCEMENT_SAVED = 'announcement-saved';

    protected static string $relationship = 'changes';

    /** @var array<string, string> */
    protected $listeners = [
        self::ANNOUNCEMENT_SAVED => '$refresh',
    ];

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return (string) __('magic-starter::admin_misc.announcements.history.title');
    }

    /**
     * Hidden until the history migration has run. No policy is asked: the panel is the gate.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return AnnouncementChange::tableExists();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('actor'))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('magic-starter::admin_misc.announcements.history.created_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('actor')
                    ->label(__('magic-starter::admin_misc.announcements.history.actor'))
                    ->state(static fn (AnnouncementChange $record): ?string => $record->actor?->getAttribute('name'))
                    ->placeholder('-'),
                $this->stateColumn('old_state'),
                $this->stateColumn('new_state'),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * One side of the change, a line per value that differs. The side a created notice comes from
     * and the side a withdrawn one goes to are empty, and the other side lists every value.
     */
    protected function stateColumn(string $side): TextColumn
    {
        return TextColumn::make($side)
            ->label(__('magic-starter::admin_misc.announcements.history.' . $side))
            ->state(fn (AnnouncementChange $record): ?array => $this->differences($record)[$side])
            ->listWithLineBreaks()
            ->placeholder('-')
            ->wrap();
    }

    /**
     * @return array{old_state: list<string>|null, new_state: list<string>|null}
     */
    protected function differences(AnnouncementChange $change): array
    {
        $locales = collect([$change->old_state, $change->new_state])
            ->flatMap(static fn (?array $state): array => [
                ...array_keys($state['title'] ?? []),
                ...array_keys($state['body'] ?? []),
            ])
            ->unique()
            ->values()
            ->all();
        [$old, $new] = [$change->old_state, $change->new_state];

        // The stored values are compared, because two of them can read alike in words.
        $side = fn (?array $state): ?array => $state === null ? null : array_values(array_filter(
            $this->lines($state, $locales),
            static fn (string $field): bool => $old === null
                || $new === null
                || data_get($old, $field) !== data_get($new, $field),
            ARRAY_FILTER_USE_KEY,
        ));

        return [
            'old_state' => $side($old),
            'new_state' => $side($new),
        ];
    }

    /**
     * A state in the words of the form, a line per field and per locale, keyed by where the state holds it.
     *
     * @param  array<string, mixed>  $state
     * @param  list<string>  $locales
     * @return array<string, string>
     */
    protected function lines(array $state, array $locales): array
    {
        $label = static fn (string $field, string $locale = ''): string => (string) __(
            'magic-starter::admin_misc.announcements.fields.' . $field,
            ['locale' => mb_strtoupper($locale)],
        );
        $moment = static fn (string $at): string => Carbon::parse($at)
            ->setTimezone(FilamentTimezone::get())
            ->isoFormat('ll LTS');
        $lines = [];

        foreach (['title', 'body'] as $field) {
            foreach ($locales as $locale) {
                $lines[$field . '.' . $locale] = $label($field, $locale) . ': '
                    . ($state[$field][$locale] ?? __('magic-starter::admin_misc.announcements.history.no_text'));
            }
        }

        $platforms = array_map(
            static fn (string $platform): string => AnnouncementPlatform::from($platform)->label(),
            $state['platforms'] ?? [],
        );

        return [
            ...$lines,
            'severity' => $label('severity') . ': ' . AnnouncementSeverity::from($state['severity'])->label(),
            'audience' => $label('audience') . ': '
                . (AnnouncementAudiences::options()[$state['audience']] ?? $state['audience']),
            'platforms' => $label('platforms') . ': '
                . (implode(', ', $platforms) ?: __('magic-starter::admin_misc.announcements.all_platforms')),
            'dismissible' => $label('dismissible') . ': '
                . __('magic-starter::admin_misc.announcements.history.' . ($state['dismissible'] ? 'yes' : 'no')),
            'starts_at' => $label('starts_at') . ': ' . $moment($state['starts_at']),
            'ends_at' => $label('ends_at') . ': ' . $moment($state['ends_at']),
        ];
    }
}
