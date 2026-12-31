<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * Why an AI task is not started, by the schedule or by hand.
 */
enum AiTaskRefusal: string
{
    /** A prompt, model, switch or covered task the definition names is not registered. */
    case FAULTY = 'faulty';
    case NO_RUN = 'no_run';
    case SWITCHED_OFF = 'switched_off';
    case TOO_SOON = 'too_soon';

    public function message(): string
    {
        return (string) __("magic-starter::admin_ai.tasks.refusals.{$this->value}");
    }
}
