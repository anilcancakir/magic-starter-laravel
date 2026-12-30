<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Concerns;

use AnilcanCakir\MagicStarter\Contracts\PreviewsPrompts;
use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\AiPromptOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiRuns\AiRunResource;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptPreview;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptPreviewer;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\AuthenticationException;
use Livewire\Attributes\Locked;
use SensitiveParameter;

/**
 * The preview action of the create and the edit page: run the body in the form, unsaved, against a
 * sample input and read the answer in the same modal.
 */
trait PreviewsPromptBody
{
    /**
     * The last answer, shown in the open modal and cleared when it opens again.
     *
     * @var array{answer: string, run: int|string|null}|null
     */
    #[Locked]
    public ?array $promptPreview = null;

    /**
     * The action, or nothing at all while the host binds no {@see PreviewsPrompts}.
     *
     * @return list<Action>
     */
    protected function previewActions(): array
    {
        if (! app()->bound(PreviewsPrompts::class)) {
            return [];
        }

        return [
            Action::make('preview')
                ->label(__('magic-starter::admin_ai.prompts.actions.preview.label'))
                ->icon(Heroicon::OutlinedBeaker)
                ->color('gray')
                ->visible(fn (): bool => AiPromptOverrideResource::definition($this->previewKey()) !== null)
                // A model call is long, and a refusal must not roll the run log back.
                ->databaseTransaction(false)
                ->modalHeading(__('magic-starter::admin_ai.prompts.actions.preview.heading'))
                ->modalDescription(__('magic-starter::admin_ai.prompts.actions.preview.description'))
                ->modalSubmitActionLabel(__('magic-starter::admin_ai.prompts.actions.preview.submit'))
                ->beforeFormFilled(function (): void {
                    $this->promptPreview = null;
                })
                ->schema([
                    Select::make('example')
                        ->label(__('magic-starter::admin_ai.prompts.fields.example'))
                        ->options(fn (): array => array_combine(
                            array_keys($this->previewSamples()),
                            array_keys($this->previewSamples()),
                        ))
                        ->visible(fn (): bool => $this->previewSamples() !== [])
                        ->dehydrated(false)
                        ->live()
                        ->afterStateUpdated(function (?string $state, Set $set): void {
                            $this->fillSample($state, $set);
                        }),
                    Textarea::make('sample_input')
                        ->label(__('magic-starter::admin_ai.prompts.fields.sample_input'))
                        ->required()
                        ->maxLength(PromptPreviewer::MAX_SAMPLE_LENGTH)
                        ->rows(6),
                    TextEntry::make('answer')
                        ->label(__('magic-starter::admin_ai.prompts.fields.answer'))
                        ->state(fn (): ?string => $this->promptPreview['answer'] ?? null)
                        ->visible(fn (): bool => $this->promptPreview !== null)
                        ->formatStateUsing(AiRunResource::keepingLineBreaks(...))
                        ->extraAttributes(AiRunResource::WRAP_ANYWHERE),
                    TextEntry::make('run')
                        ->label(__('magic-starter::admin_ai.prompts.fields.run'))
                        ->state(fn (): int|string|null => $this->promptPreview['run'] ?? null)
                        ->visible(fn (): bool => isset($this->promptPreview['run']))
                        // The run's page shows the tool calls, so they are not shown a second time here.
                        ->url(fn (): ?string => $this->previewRunUrl(), shouldOpenInNewTab: true)
                        ->color(fn (): ?string => $this->previewRunUrl() === null ? null : 'primary'),
                ])
                ->action(function (Action $action, #[SensitiveParameter] array $data): void {
                    $this->previewBody($action, (string) $data['sample_input']);

                    // Stay open, so the answer is read here and the next sample is one edit away.
                    $action->halt();
                }),
        ];
    }

    /**
     * @return array<string, Closure(): string>
     */
    private function previewSamples(): array
    {
        return AiPromptOverrideResource::definition($this->previewKey())->samples ?? [];
    }

    /**
     * Put the chosen example in the sample input. One longer than the previewer takes is refused here, with
     * the reason the run would give.
     */
    private function fillSample(?string $label, Set $set): void
    {
        $sample = $this->previewSamples()[(string) $label] ?? null;

        if ($sample === null) {
            return;
        }

        $text = $sample();

        if (mb_strlen($text) > PromptPreviewer::MAX_SAMPLE_LENGTH) {
            Notification::make()
                ->danger()
                ->title((string) __('magic-starter::admin_ai.refusals.sample_too_long', [
                    'max' => (string) PromptPreviewer::MAX_SAMPLE_LENGTH,
                ]))
                ->send();

            return;
        }

        $set('sample_input', $text);
    }

    private function previewRunUrl(): ?string
    {
        $run = $this->promptPreview['run'] ?? null;
        $resource = MagicStarterPlugin::get()->resourceFor('ai_runs');

        return $run === null || $resource === null ? null : $resource::getUrl('view', ['record' => $run]);
    }

    private function previewBody(Action $action, #[SensitiveParameter] string $sampleInput): void
    {
        $this->promptPreview = null;

        $staff = Filament::auth()->user() ?? throw new AuthenticationException;
        $record = $this->getRecord();
        $key = $this->previewKey();

        $input = [
            'key' => $key,
            'body' => $this->data['body'] ?? null,
            'loaded_default_hash' => $this->data['loaded_default_hash'] ?? null,
            'sample_input' => $sampleInput,
        ];

        /** @var PromptPreview $preview */
        $preview = ContractAction::run(
            $action,
            static fn (): PromptPreview => app(PromptPreviewer::class)->preview($staff, $input),
            'ai_prompt.previewed',
            $record,
            ['key' => $key],
        );

        $this->promptPreview = [
            'answer' => $preview->text,
            'run' => $preview->runId,
        ];
    }

    /**
     * The record's own key, or on create the one chosen in the select; empty while none is chosen.
     */
    private function previewKey(): string
    {
        $record = $this->getRecord();

        return $record instanceof AiPromptOverride ? $record->key : (string) ($this->data['key'] ?? '');
    }
}
