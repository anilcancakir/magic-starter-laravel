<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\Pages;

use AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\Actions\AiTaskActions;
use AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\AiTaskResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\Schemas\AiTaskOverview;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskDefinition;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;

/**
 * The page of one AI task, addressed by its key; a key nobody registered answers 404.
 */
class ViewAiTask extends Page
{
    protected static string $resource = AiTaskResource::class;

    #[Locked]
    public string $key = '';

    public function mount(string $key): void
    {
        abort_if(app(AiTaskRegistry::class)->find($key) === null, 404);

        $this->key = $key;
    }

    public function task(): AiTaskDefinition
    {
        return app(AiTaskRegistry::class)->get($this->key);
    }

    public function getTitle(): string|Htmlable
    {
        return $this->task()->label;
    }

    public function getBreadcrumb(): string
    {
        return $this->task()->label;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components(AiTaskOverview::components($this->task()));
    }

    /**
     * Drop the cards built before an action wrote, so the response that follows it shows what is stored now.
     */
    public function refreshContent(): void
    {
        $this->cacheSchema('content', null);
    }

    protected function getHeaderActions(): array
    {
        return AiTaskActions::all($this);
    }
}
