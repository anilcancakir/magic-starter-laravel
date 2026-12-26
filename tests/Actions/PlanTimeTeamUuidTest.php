<?php

namespace AnilcanCakir\MagicStarter\Tests\Actions;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeam;
use AnilcanCakir\MagicStarter\Traits\HasEntitlement;
use Illuminate\Database\Eloquent\Model;
use Laravel\Cashier\Billable;

/**
 * The whole life again with UUID keys and a team as the billable.
 */
class PlanTimeTeamUuidTest extends PlanTimeTest
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set([
            'magic-starter.features' => [
                Features::teams(),
                Features::billing(),
                Features::planTime(),
            ],
            'magic-starter.use_uuids' => true,
            'magic-starter.billing.billable' => 'team',
        ]);
    }

    protected function migrate(array $migrations): void
    {
        MagicStarter::useTeamModel(PlanTimeTeam::class);

        // The team tables before the columns that land on them.
        parent::migrate([
            'create_users_table.php',
            'create_teams_table.php',
            ...array_diff($migrations, ['create_users_table.php']),
        ]);
    }

    protected function makeBillable(): Model
    {
        return PlanTimeTeam::query()->create([
            'name' => 'Team',
            'personal_team' => false,
            'user_id' => $this->operator()->getKey(),
        ]);
    }
}

class PlanTimeTeam extends ConcreteTeam
{
    use Billable;
    use HasEntitlement;

    public function getForeignKey(): string
    {
        return 'team_id';
    }
}
