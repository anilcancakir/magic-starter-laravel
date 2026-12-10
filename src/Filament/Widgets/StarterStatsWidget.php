<?php

namespace AnilcanCakir\MagicStarter\Filament\Widgets;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Laravel\Cashier\Cashier;

/**
 * The headline counts: users, guests, teams, scheduled deletions and active
 * subscriptions, teams and subscriptions only where their feature is on.
 *
 * Where the user model applies `HasGuestSupport`, "Users" and "Teams" count
 * real people and the teams they own, and guests get a figure of their own;
 * a guest account costs one tap to make and would otherwise swamp the numbers.
 * Without the trait there are no guests and the counts are plain. The trait is
 * probed rather than the guest-auth feature, because an application may create
 * guests itself with that feature off.
 */
class StarterStatsWidget extends StatsOverviewWidget
{
    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $users = MagicStarter::userModel();
        $hasGuests = method_exists($users, 'isGuest');

        $stats = [
            Stat::make(
                __('magic-starter::admin_misc.dashboard.stats.users'),
                $users::query()->when($hasGuests, fn (Builder $query) => $query->where('is_guest', false))->count(),
            ),
        ];

        if ($hasGuests) {
            $stats[] = Stat::make(
                __('magic-starter::admin_misc.dashboard.stats.guests'),
                $users::query()->where('is_guest', true)->count(),
            );
        }

        if (Features::hasTeamFeatures()) {
            $teams = MagicStarter::teamModel();

            $stats[] = Stat::make(
                __('magic-starter::admin_misc.dashboard.stats.teams'),
                $teams::query()
                    ->when($hasGuests, fn (Builder $query) => $query->whereHas(
                        'owner',
                        fn (Builder $owner) => $owner->where('is_guest', false),
                    ))
                    ->count(),
            );
        }

        $stats[] = Stat::make(
            __('magic-starter::admin_misc.dashboard.stats.scheduled_deletions'),
            $users::query()->whereNotNull('deletion_scheduled_at')->count(),
        );

        if (Features::hasBillingFeatures()) {
            /** @var class-string<Model> $subscriptions */
            $subscriptions = Cashier::$subscriptionModel;

            $stats[] = Stat::make(
                __('magic-starter::admin_misc.dashboard.stats.active_subscriptions'),
                $subscriptions::query()->scopes(['active'])->count(),
            );
        }

        return $stats;
    }
}
