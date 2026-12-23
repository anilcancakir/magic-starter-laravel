<?php

namespace AnilcanCakir\MagicStarter\Support\AiPrompts;

use AnilcanCakir\MagicStarter\Contracts\PreviewsPrompts;
use RuntimeException;

/**
 * Thrown by a {@see PreviewsPrompts} binding that will not call the model: no key is configured, a
 * budget is spent.
 *
 * It is an answer, not a failure. The staff member reads the message as it is, so write it for them
 * and quote no provider in it. Nothing is reported, no run is kept and the hourly limit is not
 * touched, so throw it before the provider is called: what a call costs would be recorded nowhere.
 */
class PromptPreviewRefused extends RuntimeException {}
