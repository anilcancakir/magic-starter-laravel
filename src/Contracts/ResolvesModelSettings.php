<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Support\AiModels\ResolvedModelSettings;
use InvalidArgumentException;

/**
 * Answers the model, fallback and limits a registered AI task is called with.
 *
 * With the ai-models feature off, or while the database cannot be read, that is
 * the registered code defaults, so a host calls it always and never branches.
 */
interface ResolvesModelSettings
{
    /**
     * @throws InvalidArgumentException When no task is registered under the key.
     */
    public function resolve(string $key): ResolvedModelSettings;
}
