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

    /**
     * Fixed rather than read from the shared static property, as the resource base does: the panel
     * is the gate.
     */
    public static function shouldSkipAuthorization(): bool
    {
        return true;
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return (string) __('magic-starter::admin_misc.announcements.history.title');
    }

    /**
     * Hidden until the history migration has run.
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
        $old = $change->old_state === null ? null : $this->lines($change->old_state, $locales);
        $new = $change->new_state === null ? null : $this->lines($change->new_state, $locales);

        // Both sides list the same fields in the same order, so a line differs exactly where its field does.
        return [
            'old_state' => $old === null ? null : array_values(array_diff_assoc($old, $new ?? [])),
            'new_state' => $new === null ? null : array_values(array_diff_assoc($new, $old ?? [])),
        ];
    }

    /**
     * A state in the words of the form, a line per field and per locale.
     *
     * @param  array<string, mixed>  $state
     * @param  list<string>  $locales
     * @return list<string>
     */
    protected function lines(array $state, array $locales): array
    {
        $label = static fn (string $field, string $locale = ''): string => (string) __(
            'magic-starter::admin_misc.announcements.fields.' . $field,
            ['locale' => mb_strtoupper($locale)],
        );
        $moment = static fn (string $at): string => Carbon::parse($at)
            ->setTimezone(FilamentTimezone::get())
            ->isoFormat('ll LT');
        $lines = [];

        foreach (['title', 'body'] as $field) {
            foreach ($locales as $locale) {
                $lines[] = $label($field, $locale) . ': ' . ($state[$field][$locale] ?? '-');
            }
        }

        $platforms = array_map(
            static fn (string $platform): string => AnnouncementPlatform::from($platform)->label(),
            $state['platforms'] ?? [],
        );

        return [
            ...$lines,
            $label('severity') . ': ' . AnnouncementSeverity::from($state['severity'])->label(),
            $label('audience') . ': ' . (AnnouncementAudiences::options()[$state['audience']] ?? $state['audience']),
            $label('platforms') . ': ' . (implode(', ', $platforms)
                ?: __('magic-starter::admin_misc.announcements.all_platforms')),
            $label('dismissible') . ': ' . __('magic-starter::admin_misc.announcements.history.'
                . ($state['dismissible'] ? 'yes' : 'no')),
            $label('starts_at') . ': ' . $moment($state['starts_at']),
            $label('ends_at') . ': ' . $moment($state['ends_at']),
        ];
    }
}
