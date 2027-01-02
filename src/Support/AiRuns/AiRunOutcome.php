<?php

namespace AnilcanCakir\MagicStarter\Support\AiRuns;

use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use InvalidArgumentException;

/**
 * How a run ended, as the host saw it after its last attempt: it either
 * succeeded or failed. RUNNING is the recorder's own opening state and
 * ABANDONED the prune's verdict, so neither is the host's to report.
 *
 * Provider, model, usage and cost are not part of it: finishing a run folds
 * them from the recorded attempts. `output`, `structured` and `errorMessage`
 * are bodies: masked and capped when written.
 */
final readonly class AiRunOutcome
{
    /**
     * @param  array<array-key, mixed>|null  $structured  The decoded structured answer, when the call asked for one.
     * @param  int|null  $durationMs  Wall time of the whole run, every attempt and wait included.
     * @param  list<AiRunPicture>  $pictures  The pictures the model made.
     *
     * @throws InvalidArgumentException when the status is neither SUCCEEDED nor FAILED
     */
    public function __construct(
        public AiRunStatus $status,
        public ?string $output = null,
        public ?array $structured = null,
        public ?string $errorClass = null,
        public ?string $errorMessage = null,
        public ?int $durationMs = null,
        public array $pictures = [],
    ) {
        if ($status !== AiRunStatus::SUCCEEDED && $status !== AiRunStatus::FAILED) {
            throw new InvalidArgumentException('A run either succeeded or failed.');
        }
    }
}
