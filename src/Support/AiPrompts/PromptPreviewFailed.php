<?php

namespace AnilcanCakir\MagicStarter\Support\AiPrompts;

use RuntimeException;
use Throwable;

/**
 * What the exception handler gets when a preview throws: the class, the code and the place of the
 * cause, and never its message, because a provider's message often quotes the prompt or the sample.
 *
 * The cause is not chained as the previous exception either, since a logger prints the whole chain.
 */
final class PromptPreviewFailed extends RuntimeException
{
    public function __construct(string $key, Throwable $cause)
    {
        parent::__construct(sprintf(
            'The preview of the prompt [%s] failed with [%s], code [%s].',
            $key,
            $cause::class,
            $cause->getCode(),
        ));

        // The report points at the line that threw, not at the previewer.
        $this->file = $cause->getFile();
        $this->line = $cause->getLine();
    }
}
