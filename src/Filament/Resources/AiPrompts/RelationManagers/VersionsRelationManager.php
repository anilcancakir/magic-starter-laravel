<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\RelationManagers;

use AnilcanCakir\MagicStarter\Contracts\SavesAiPromptOverrides;
use AnilcanCakir\MagicStarter\Enums\AiPromptOverrideChange;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\AiPromptOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Schemas\AiPromptOverrideForm;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Models\AiPromptOverrideVersion;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Every body the override was saved with and every removal, newest first, and the way back to a body.
 *
 * A restore is a save of the version's body through {@see SavesAiPromptOverrides}, with that
 * contract's refusals, so it adds a version and rewrites none. A version written against another code
 * default asks for the same review tick a stale override does.
 */
class VersionsRelationManager extends RelationManager
{
    /**
     * Sent by the edit page after a save, which left a version this table does not show yet.
     */
    public const OVERRIDE_SAVED = 'ai-prompt-override-saved';

    protected static string $relationship = 'versions';

    protected static bool $shouldSkipAuthorization = true;

    /** @var array<string, string> */
    protected $listeners = [
        self::OVERRIDE_SAVED => '$refresh',
    ];

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return (string) __('magic-starter::admin_ai.prompts.versions.title');
    }

    /**
     * Hidden until the versions migration has run.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return AiPromptOverrideVersion::tableExists();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('savedBy'))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('magic-starter::admin_ai.prompts.versions.created_at'))
                    ->dateTime()
                    ->sinceTooltip(),
                TextColumn::make('change')
                    ->label(__('magic-starter::admin_ai.prompts.versions.change'))
                    ->state(static fn (AiPromptOverrideVersion $record): string => (string) __(
                        'magic-starter::admin_ai.prompts.versions.changes.'
                        . ($record->change ?? AiPromptOverrideChange::SAVED)->value,
                    )),
                TextColumn::make('savedBy.email')
                    ->label(__('magic-starter::admin_ai.prompts.versions.saved_by'))
                    ->placeholder(__('magic-starter::admin_ai.prompts.versions.unknown_author')),
                TextColumn::make('body')
                    ->label(__('magic-starter::admin_ai.prompts.fields.body'))
                    ->limit(80)
                    ->wrap(),
            ])
            ->recordActions([
                $this->restoreAction(),
            ]);
    }

    protected function restoreAction(): Action
    {
        return Action::make('restore')
            ->label(__('magic-starter::admin_ai.prompts.versions.restore.label'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->modalHeading(__('magic-starter::admin_ai.prompts.versions.restore.heading'))
            ->modalDescription(__('magic-starter::admin_ai.prompts.versions.restore.description'))
            ->modalSubmitActionLabel(__('magic-starter::admin_ai.prompts.versions.restore.label'))
            // The save below a removal holds the same body.
            ->visible(fn (AiPromptOverrideVersion $record): bool => ! $record->isRemoval()
                && $record->body !== $this->override()->body)
            ->schema([
                // The default this modal opened on, which the save compares with the live one.
                Hidden::make('loaded_default_hash')
                    ->default(fn (): ?string => $this->liveDefaultHash()),
                // The version in use when the diff was drawn, so a body saved since is not replaced unseen.
                Hidden::make('loaded_version')
                    ->default(function (): string|int|null {
                        $newest = AiPromptOverrideVersion::newestFor($this->override()->key);

                        // Read after the version, so the diff never shows a body older than it.
                        $this->override()->refresh();

                        return $newest?->getKey();
                    }),
                $this->diffEntry(
                    'diff',
                    __('magic-starter::admin_ai.prompts.versions.diff_current'),
                    __('magic-starter::admin_ai.prompts.diff.current'),
                    fn (): string => $this->override()->body,
                ),
                $this->diffEntry(
                    'default_diff',
                    __('magic-starter::admin_ai.prompts.fields.diff'),
                    __('magic-starter::admin_ai.prompts.diff.from'),
                    fn (): string => (string) AiPromptOverrideResource::definition($this->override()->key)?->body(),
                )
                    ->visible(fn (AiPromptOverrideVersion $record): bool => $this->needsReview($record)),
                Checkbox::make('reviewed')
                    ->label(__('magic-starter::admin_ai.prompts.fields.reviewed'))
                    ->accepted()
                    ->validationMessages([
                        'accepted' => __('magic-starter::admin_ai.prompts.validation.reviewed'),
                    ])
                    ->visible(fn (AiPromptOverrideVersion $record): bool => $this->needsReview($record)),
            ])
            ->successNotificationTitle(__('magic-starter::admin_ai.prompts.versions.restore.success'))
            // Reloads the editor, which still holds the replaced body.
            ->successRedirectUrl(fn (): string => AiPromptOverrideResource::getUrl('edit', [
                'record' => $this->getOwnerRecord(),
            ]))
            ->action(function (Action $action, AiPromptOverrideVersion $record, array $data): void {
                $actor = Filament::auth()->user() ?? throw new AuthenticationException;

                ContractAction::run(
                    $action,
                    static fn (): AiPromptOverride => app(SavesAiPromptOverrides::class)->save($actor, [
                        'key' => $record->key,
                        'body' => $record->body,
                        'loaded_default_hash' => $data['loaded_default_hash'] ?? null,
                        'loaded_version' => $data['loaded_version'] ?? null,
                    ]),
                    'ai_prompt.restored',
                    $this->getOwnerRecord(),
                    ['version' => $record->getKey()],
                );
            });
    }

    /**
     * The diff from the given body to the version's, which is what a restore would change.
     *
     * @param  Closure(): string  $from
     */
    protected function diffEntry(string $name, string $heading, string $fromLabel, Closure $from): ViewEntry
    {
        return ViewEntry::make($name)
            ->hiddenLabel()
            ->view(AiPromptOverrideForm::diffView())
            ->viewData(static fn (AiPromptOverrideVersion $record): array => [
                'diff' => AiPromptOverrideForm::unifiedDiff(
                    $from(),
                    $record->body,
                    $fromLabel,
                    (string) __('magic-starter::admin_ai.prompts.diff.version'),
                ),
                'heading' => $heading,
                'identical' => __('magic-starter::admin_ai.prompts.diff.identical'),
            ]);
    }

    /**
     * Whether the version was written against another code default than the live one.
     */
    protected function needsReview(AiPromptOverrideVersion $version): bool
    {
        $live = $this->liveDefaultHash();

        return $live !== null && $live !== $version->default_hash;
    }

    protected function liveDefaultHash(): ?string
    {
        return AiPromptOverrideResource::definition($this->override()->key)?->defaultHash();
    }

    private function override(): AiPromptOverride
    {
        /** @var AiPromptOverride $override */
        $override = $this->getOwnerRecord();

        return $override;
    }
}
