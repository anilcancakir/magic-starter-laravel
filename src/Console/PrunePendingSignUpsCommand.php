<?php

namespace AnilcanCakir\MagicStarter\Console;

use AnilcanCakir\MagicStarter\Models\PendingSignUp;
use Illuminate\Console\Command;

/**
 * Deletes the pending sign-ups that have expired.
 *
 * Registered and scheduled by the provider with the `pending-sign-up` feature. A table that does not exist is
 * skipped, since the feature can be on before the migration has run.
 */
class PrunePendingSignUpsCommand extends Command
{
    public const NAME = 'magic-starter:pending-sign-ups:prune';

    /**
     * @var string
     */
    protected $signature = self::NAME;

    /**
     * @var string
     */
    protected $description = 'Delete the pending sign-ups that have expired';

    public function handle(): int
    {
        $model = new PendingSignUp;

        if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            $this->components->info("Skipped pruning: {$model->getTable()} does not exist.");

            return self::SUCCESS;
        }

        $deleted = PendingSignUp::query()->where('expires_at', '<=', now())->delete();

        $this->components->info(sprintf(
            'Pruned %d pending sign-%s.',
            $deleted,
            $deleted === 1 ? 'up' : 'ups',
        ));

        return self::SUCCESS;
    }
}
