<?php

namespace AnilcanCakir\MagicStarter\Support\AiRuns;

use AnilcanCakir\MagicStarter\Enums\AiPromptSource;

/**
 * What a host knows when it opens a run: one logical model call, before any
 * provider is tried.
 *
 * `model` is the model the host asked for; the run's model is replaced by the
 * one that actually answered when the run finishes. `instructions`, `input` and
 * the `context` values are bodies: masked and capped when written.
 */
final readonly class AiRunStart
{
    /**
     * @param  string  $feature  The host's own name for the calling feature, `incident.analysis`; 100 chars at most.
     * @param  int|string|null  $teamId  The team the call is made for; an integer or a UUID key.
     * @param  string|null  $subjectType  The morph type of the record the call is about.
     * @param  AiPromptSource  $source  Where the prompt came from; CODE unless an override supplied it.
     * @param  string|null  $promptHash  A 64-char sha256 of the prompt, so identical prompts group together.
     * @param  array<string, string>  $context  Named context blocks sent with the prompt.
     * @param  list<string>  $tools  The names of the tools offered to the model.
     * @param  string|null  $settingsHash  The `hash` of the resolved model settings the call is made with.
     * @param  int|string|null  $startedBy  The key of the staff member who started the work by hand; an integer or
     *                                      a UUID key.
     * @param  list<AiRunPicture>  $pictures  The pictures sent to the model.
     */
    public function __construct(
        public string $feature,
        public int|string|null $teamId = null,
        public ?string $subjectType = null,
        public int|string|null $subjectId = null,
        public AiPromptSource $source = AiPromptSource::CODE,
        public ?string $promptHash = null,
        public ?string $model = null,
        public ?string $instructions = null,
        public ?string $input = null,
        public array $context = [],
        public array $tools = [],
        public ?string $settingsHash = null,
        public int|string|null $startedBy = null,
        public array $pictures = [],
    ) {}
}
