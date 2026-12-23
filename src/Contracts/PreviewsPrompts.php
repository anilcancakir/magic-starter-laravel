<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptPreview;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptPreviewFailed;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptPreviewRefused;
use Illuminate\Contracts\Auth\Authenticatable;
use Throwable;

/**
 * Contract for trying an unsaved prompt body on a sample input from the prompt workbench.
 *
 * DELIBERATELY SHIPPED WITH NO DEFAULT IMPLEMENTATION AND NO BINDING, like
 * {@see RespondsToSupport}: the package calls no model, and with nothing bound
 * the workbench has no preview action.
 *
 * The package validates the body, counts the call against the staff member's
 * hourly limit and records the run, so an implementation does none of that: one
 * that also writes to {@see RecordsAiRuns} records every preview twice.
 *
 * An implementation that will not call the model (no key is configured, a budget
 * is spent) throws a {@see PromptPreviewRefused} before the call: staff read its
 * message, and the preview is neither reported nor counted nor kept as a run.
 *
 * Failure mode: any other throw is reported to the exception handler as a
 * {@see PromptPreviewFailed}, which names the exception's class, code and origin
 * and leaves its message out, because a provider's message often quotes the
 * body or the sample. Staff see only that the preview failed. An implementation
 * that needs the message logs it itself.
 */
interface PreviewsPrompts
{
    /**
     * Run the body against the sample input through the host's own gateway and answer the text.
     *
     * @param  string  $key  The registered prompt the body belongs to.
     * @param  string  $text  The unsaved body followed by the code boundary: what a saved body would send.
     * @param  string  $sampleInput  Free text staff typed; treat it as untrusted user input.
     *
     * @throws PromptPreviewRefused with a message for the staff member, when the model will not be called
     * @throws Throwable on any provider failure
     */
    public function preview(Authenticatable $staff, string $key, string $text, string $sampleInput): PromptPreview;
}
