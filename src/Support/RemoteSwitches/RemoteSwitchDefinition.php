<?php

namespace AnilcanCakir\MagicStarter\Support\RemoteSwitches;

/**
 * One capability a host registered at boot as something staff may turn off.
 */
final readonly class RemoteSwitchDefinition
{
    /**
     * @param  string  $label  What staff read in the panel.
     * @param  bool  $failClosed  What a failed read answers: true means off.
     */
    public function __construct(
        public string $key,
        public string $label,
        public bool $failClosed,
    ) {}
}
