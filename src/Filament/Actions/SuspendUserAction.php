<?php

namespace AnilcanCakir\MagicStarter\Filament\Actions;

use AnilcanCakir\MagicStarter\Actions\SuspendUser;
use AnilcanCakir\MagicStarter\Contracts\SuspendsUsers;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use AnilcanCakir\MagicStarter\Support\Suspensions\SuspensionReasons;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * "Suspend" on a user's page and in the user list.
 *
 * The form opens on the suspension that runs, note included, so staff read why it was made and change
 * its end in one place. It is hidden on the operator's own account, which the contract refuses as
 * well, and Filament refuses to call a hidden action.
 */
class SuspendUserAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'suspend';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $key = 'magic-starter::admin_users.actions.suspend';

        $this
            ->label(__("{$key}.label"))
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__("{$key}.description"))
            ->successNotificationTitle(__("{$key}.success"))
            ->visible(static fn (Model $record): bool => Features::hasSuspensionFeatures()
                && Filament::auth()->user() !== null
                && ! $record->is(Filament::auth()->user()))
            ->fillForm(static fn (Model $record): array => static::current($record))
            ->schema([
                Select::make('reason')
                    ->label(__("{$key}.reason"))
                    ->options(static fn (): array => SuspensionReasons::options())
                    ->required(),
                DateTimePicker::make('until')
                    ->label(__("{$key}.until"))
                    ->helperText(__("{$key}.until_help"))
                    ->seconds(false)
                    // Filament checks the clock time staff picked, not the moment it stands for,
                    // so the limit is the same clock's reading and not the server's.
                    ->after(static fn (DateTimePicker $component): string => Carbon::now(
                        $component->getTimezone(),
                    )->toDateTimeString()),
                Textarea::make('note')
                    ->label(__("{$key}.note"))
                    ->helperText(__("{$key}.note_help"))
                    ->rows(3)
                    ->maxLength(SuspendUser::MAX_NOTE_LENGTH),
            ])
            ->action(function (Model&Authenticatable $record, array $data): void {
                $this->suspend($record, $data);
            });
    }

    /**
     * The form's state for this user: empty unless a suspension runs.
     *
     * @return array{reason?: string|null, until?: Carbon|null, note?: mixed}
     */
    protected static function current(Model $record): array
    {
        $suspension = Suspension::of($record);

        return $suspension === null ? [] : [
            'reason' => $suspension->reason,
            'until' => $suspension->until,
            'note' => $record->getAttribute('suspension_note'),
        ];
    }

    /**
     * Suspend the user as the signed-in panel user, audited as `user.suspended` with what was chosen.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthenticationException when no panel user is signed in
     */
    protected function suspend(Model&Authenticatable $record, array $data): void
    {
        $actor = Filament::auth()->user() ?? throw new AuthenticationException;

        ContractAction::run(
            $this,
            static fn () => app(SuspendsUsers::class)->suspend($actor, $record, $data),
            'user.suspended',
            $record,
            [
                'reason' => (string) $data['reason'],
                'until' => filled($data['until'] ?? null)
                    ? Carbon::parse($data['until'])->toIso8601ZuluString()
                    : null,
                'note' => $data['note'] ?? null,
            ],
        );

        $this->success();
    }
}
