<?php

namespace AnilcanCakir\MagicStarter\Support\RemoteSwitches;

/**
 * A switch that is off for one caller, with what to tell the person.
 */
final readonly class SwitchedOff
{
    /**
     * @param  string|null  $message  In the current locale; null when staff gave no reason.
     */
    public function __construct(
        public string $key,
        public ?string $message,
    ) {}
}
