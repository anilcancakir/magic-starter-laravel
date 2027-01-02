<?php

namespace AnilcanCakir\MagicStarter\Support\AiRuns;

use SensitiveParameter;

/**
 * One picture of a model call: one sent to the model (on {@see AiRunStart}) or one the model made (on
 * {@see AiRunOutcome}).
 *
 * The recorder stores it only while `magic-starter.ai_runs.pictures.disk` names a disk, only when it is a real
 * jpeg, png, webp or gif, and only for a feature whose texts the log may keep.
 */
final readonly class AiRunPicture
{
    /**
     * @param  string  $bytes  The content of the file.
     * @param  string  $mime  What the host calls it; the stored type is read from the bytes.
     * @param  string|null  $label  Shown under the thumbnail; 100 chars at most.
     * @param  int|null  $keepFor  Hours after which the prune deletes this picture although the run stays; null keeps
     *                             it as long as the bodies of the run.
     */
    public function __construct(
        #[SensitiveParameter]
        public string $bytes,
        public string $mime,
        public ?string $label = null,
        public ?int $keepFor = null,
    ) {}
}
