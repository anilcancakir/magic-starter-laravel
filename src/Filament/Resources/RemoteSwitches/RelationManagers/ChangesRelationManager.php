<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\RelationManagers;

use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\RemoteSwitchResource;
use AnilcanCakir\MagicStarter\Models\RemoteSwitchChange;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRule;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Who changed one switch, when, and from what to what. Read-only: a row is history.
 */
class ChangesRelationManager extends RelationManager
{
    protected static string $relationship = 'changes';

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
        return (string) __('magic-starter::admin_switches.history.title');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('actor'))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('magic-starter::admin_switches.history.created_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('actor')
                    ->label(__('magic-starter::admin_switches.history.actor'))
                    ->state(static fn (RemoteSwitchChange $record): ?string => $record->actor?->getAttribute('name'))
                    ->placeholder(RemoteSwitchResource::ABSENT),
                $this->stateColumn('old_state'),
                $this->stateColumn('new_state'),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * One side of the change, with the reasons the person was shown underneath.
     */
    protected function stateColumn(string $side): TextColumn
    {
        $rule = static fn (RemoteSwitchChange $record): RemoteSwitchRule => RemoteSwitchRule::fromArray(
            $record->getAttribute($side),
        );

        return TextColumn::make($side)
            ->label(__('magic-starter::admin_switches.history.' . $side))
            ->state(static fn (RemoteSwitchChange $record): string => RemoteSwitchResource::describe($rule($record)))
            ->description(static fn (RemoteSwitchChange $record): string => implode(' / ', $rule($record)->reason))
            ->wrap();
    }
}
