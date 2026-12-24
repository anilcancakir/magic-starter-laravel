<?php

namespace AnilcanCakir\MagicStarter\Filament\Actions;

use AnilcanCakir\MagicStarter\Contracts\LiftsSuspensions;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * "Lift suspension" on a user's page and in the user list, shown while a suspension runs.
 *
 * The operator's own account needs no check here: a suspended member of staff has no panel access.
 */
class LiftSuspensionAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'lift_suspension';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $key = 'magic-starter::admin_users.actions.lift_suspension';

        $this
            ->label(__("{$key}.label"))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->requiresConfirmation()
            ->modalDescription(__("{$key}.description"))
            ->successNotificationTitle(__("{$key}.success"))
            ->failureNotificationTitle(__("{$key}.failure"))
            ->visible(static fn (Model $record): bool => Suspension::of($record) !== null)
            ->action(function (Model&Authenticatable $record): void {
                $this->lift($record);
            });
    }

    /**
     * Lift the suspension as the signed-in panel user, audited as `user.suspension_lifted`.
     *
     * @throws AuthenticationException when no panel user is signed in
     */
    protected function lift(Model&Authenticatable $record): void
    {
        $actor = Filament::auth()->user() ?? throw new AuthenticationException;

        $lifted = ContractAction::run(
            $this,
            static fn (): bool => app(LiftsSuspensions::class)->lift($actor, $record),
            'user.suspension_lifted',
            $record,
        );

        $lifted ? $this->success() : $this->failure();
    }
}
