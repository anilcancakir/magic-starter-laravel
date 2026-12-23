<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\Announcements;

use AnilcanCakir\MagicStarter\Contracts\CreatesAnnouncements;
use AnilcanCakir\MagicStarter\Contracts\UpdatesAnnouncements;
use AnilcanCakir\MagicStarter\Enums\AnnouncementPlatform;
use AnilcanCakir\MagicStarter\Enums\AnnouncementSeverity;
use AnilcanCakir\MagicStarter\Filament\AdminNavigationGroup;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages\CreateAnnouncement;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages\EditAnnouncement;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages\ListAnnouncements;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages\ViewAnnouncement;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\RelationManagers\ChangesRelationManager;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Schemas\AnnouncementForm;
use AnilcanCakir\MagicStarter\Filament\Resources\MagicStarterResource;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Models\Announcement;
use AnilcanCakir\MagicStarter\Support\AnnouncementAudiences;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * The time-boxed notices staff show the app's users.
 *
 * Writes leave through {@see CreatesAnnouncements} and {@see UpdatesAnnouncements}, and the
 * delete through the edit page's header action. A withdrawn notice stays readable behind the
 * trashed filter and is never edited again.
 */
class AnnouncementResource extends MagicStarterResource
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Communication;

    protected static ?int $navigationSort = 30;

    protected static function resolveModel(): string
    {
        return Announcement::class;
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('magic-starter::admin_misc.announcements.navigation_label');
    }

    public static function getModelLabel(): string
    {
        return (string) __('magic-starter::admin_misc.announcements.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return (string) __('magic-starter::admin_misc.announcements.plural_model_label');
    }

    public static function form(Schema $schema): Schema
    {
        return AnnouncementForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label(__('magic-starter::admin_misc.announcements.columns.title'))
                    ->state(static fn (Announcement $record): string => $record->titleIn(app()->getLocale()))
                    ->limit(60),
                TextColumn::make('severity')
                    ->label(__('magic-starter::admin_misc.announcements.columns.severity'))
                    ->badge()
                    ->formatStateUsing(static fn (AnnouncementSeverity $state): string => $state->label())
                    ->color(static fn (AnnouncementSeverity $state): string => match ($state) {
                        AnnouncementSeverity::INFO => 'info',
                        AnnouncementSeverity::WARNING => 'warning',
                    }),
                TextColumn::make('audience')
                    ->label(__('magic-starter::admin_misc.announcements.columns.audience'))
                    ->formatStateUsing(static fn (string $state): string => AnnouncementAudiences::options()[$state]
                        ?? $state),
                TextColumn::make('platforms')
                    ->label(__('magic-starter::admin_misc.announcements.columns.platforms'))
                    ->formatStateUsing(static fn (string $state): string => AnnouncementPlatform::from($state)->label())
                    ->placeholder(__('magic-starter::admin_misc.announcements.all_platforms')),
                TextColumn::make('starts_at')
                    ->label(__('magic-starter::admin_misc.announcements.columns.starts_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('ends_at')
                    ->label(__('magic-starter::admin_misc.announcements.columns.ends_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('updater.name')
                    ->label(__('magic-starter::admin_misc.announcements.columns.updated_by'))
                    ->placeholder('-'),
                TextColumn::make('updated_at')
                    ->label(__('magic-starter::admin_misc.announcements.columns.updated_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                TrashedFilter::make(),
            ])
            ->recordUrl(static fn (Announcement $record): string => static::getUrl(
                $record->trashed() ? 'view' : 'edit',
                ['record' => $record],
            ))
            ->defaultSort('starts_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            ChangesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAnnouncements::route('/'),
            'create' => CreateAnnouncement::route('/create'),
            'view' => ViewAnnouncement::route('/{record}'),
            'edit' => EditAnnouncement::route('/{record}/edit'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function createRecordUsing(array $data, Authenticatable $actor): Model
    {
        /** @var Model $announcement */
        $announcement = ContractAction::run(
            null,
            static fn () => app(CreatesAnnouncements::class)->create($actor, $data),
            'announcement.created',
            null,
        );

        return $announcement;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function updateRecordUsing(Model $record, array $data, Authenticatable $actor): Model
    {
        ContractAction::run(
            null,
            static fn () => app(UpdatesAnnouncements::class)->update($actor, $record, $data),
            'announcement.updated',
            $record,
        );

        return $record->refresh();
    }
}
