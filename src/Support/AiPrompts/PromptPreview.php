<?php

namespace AnilcanCakir\MagicStarter\Support\AiPrompts;

use AnilcanCakir\MagicStarter\Contracts\PreviewsPrompts;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunAttemptData;

/**
 * What a {@see PreviewsPrompts} binding answers for one preview.
 *
 * `runId` is the package's to fill, once it recorded the run; it stays null
 * while the ai-runs feature is off.
 */
final readonly class PromptPreview
{
    /**
     * @param  list<AiRunAttemptData>  $attempts  The provider calls the preview made; without them its run carries no
     *                                            provider, usage or cost.
     */
    public function __construct(
        public string $text,
        public array $attempts = [],
        public int|string|null $runId = null,
    ) {}

    public function recordedAs(int|string|null $runId): self
    {
        return new self($this->text, $this->attempts, $runId);
    }
}
