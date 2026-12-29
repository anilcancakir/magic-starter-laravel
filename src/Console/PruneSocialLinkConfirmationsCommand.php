<?php

namespace AnilcanCakir\MagicStarter\Console;

use AnilcanCakir\MagicStarter\Models\SocialLinkConfirmation;
use Illuminate\Console\Command;

/**
 * Deletes the social link confirmations that have expired.
 *
 * Registered and scheduled by the provider with the `social-link-confirmation` feature. A table that does not exist
 * is skipped, since the feature can be on before the migration has run.
 */
class PruneSocialLinkConfirmationsCommand extends Command
{
    public const NAME = 'magic-starter:social-links:prune';

    /**
     * @var string
     */
    protected $signature = self::NAME;

    /**
     * @var string
     */
    protected $description = 'Delete the social link confirmations that have expired';

    public function handle(): int
    {
        $model = new SocialLinkConfirmation;

        if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            $this->components->info("Skipped pruning: {$model->getTable()} does not exist.");

            return self::SUCCESS;
        }

        $deleted = SocialLinkConfirmation::query()->where('expires_at', '<=', now())->delete();

        $this->components->info(sprintf(
            'Pruned %d social link confirmation%s.',
            $deleted,
            $deleted === 1 ? '' : 's',
        ));

        return self::SUCCESS;
    }
}
