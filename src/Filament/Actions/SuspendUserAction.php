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
use Filament\Support\Facades\FilamentTimezone;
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
 *
 * The end is a date and time staff pick, or, when `magic-starter.suspensions.lengths` lists lengths in
 * days, one of those lengths and nothing else. The list narrows this form only: the
 * {@see SuspendsUsers} contract still takes any future end from your own code.
 */
class SuspendUserAction extends Action
{
    /**
     * The choice for the length without an end.
     */
    private const FOREVER = 'forever';

    /**
     * The choice that leaves a running suspension's end as it is.
     */
    private const KEEP = 'keep';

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
            ->schema(fn (): array => [
                Select::make('reason')
                    ->label(__("{$key}.reason"))
                    ->options(static fn (): array => SuspensionReasons::options())
                    ->required(),
                static::endField($key),
                Textarea::make('note')
                    ->label(__("{$key}.note"))
                    ->helperText(__("{$key}.note_help"))
                    ->rows(3)
                    ->maxLength(SuspendUser::MAX_NOTE_LENGTH),
            ])
            ->action(function (Model&Authenticatable $record, array $data): void {
                $this->suspend($record, static::withEnd($record, $data));
            });
    }

    /**
     * The field that decides the end: a picker, or a choice of the configured lengths. Filament refuses
     * a value the choice does not offer.
     */
    protected static function endField(string $key): DateTimePicker|Select
    {
        if (static::lengths() === null) {
            return DateTimePicker::make('until')
                ->label(__("{$key}.until"))
                ->helperText(__("{$key}.until_help"))
                ->seconds(false)
                // Filament checks the clock time staff picked, not the moment it stands for,
                // so the limit is the same clock's reading and not the server's.
                ->after(static fn (DateTimePicker $component): string => Carbon::now(
                    $component->getTimezone(),
                )->toDateTimeString());
        }

        return Select::make('length')
            ->label(__("{$key}.length"))
            ->options(static fn (Model $record): array => static::lengthOptions($record, $key))
            ->selectablePlaceholder(false)
            ->required();
    }

    /**
     * The lengths staff choose from, days or null for no end, or null when the config lists none and the
     * form keeps its picker.
     *
     * @return list<int|null>|null
     */
    protected static function lengths(): ?array
    {
        $configured = config('magic-starter.suspensions.lengths');

        if (! is_array($configured) || $configured === []) {
            return null;
        }

        return array_values(array_filter(
            $configured,
            static fn (mixed $length): bool => $length === null || (is_int($length) && $length > 0),
        ));
    }

    /**
     * The choices, led by the running suspension's own end when no listed length says the same.
     *
     * @return array<int|string, string>
     */
    protected static function lengthOptions(Model $record, string $key): array
    {
        $lengths = static::lengths() ?? [];
        $suspension = Suspension::of($record);
        $options = [];

        if ($suspension !== null && ($suspension->until !== null || ! in_array(null, $lengths, true))) {
            $options[self::KEEP] = $suspension->until === null
                ? (string) __("{$key}.keep_forever")
                : (string) __("{$key}.keep_until", [
                    'date' => $suspension->until->copy()
                        ->setTimezone(FilamentTimezone::get())
                        ->isoFormat('LLL'),
                ]);
        }

        foreach ($lengths as $length) {
            $options[$length ?? self::FOREVER] = $length === null
                ? (string) __("{$key}.forever")
                : trans_choice("{$key}.days", $length, ['count' => $length]);
        }

        return $options;
    }

    /**
     * The chosen length turned into the `until` the contract takes; data from the picker passes as it is.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected static function withEnd(Model $record, array $data): array
    {
        if (! array_key_exists('length', $data)) {
            return $data;
        }

        $length = (string) $data['length'];
        unset($data['length']);

        $data['until'] = match ($length) {
            self::KEEP => Suspension::of($record)?->until,
            self::FOREVER => null,
            default => Carbon::now()->addDays((int) $length),
        };

        return $data;
    }

    /**
     * The form's state for this user: empty unless a suspension runs.
     *
     * @return array{reason?: string|null, until?: Carbon|null, length?: string, note?: mixed}
     */
    protected static function current(Model $record): array
    {
        $suspension = Suspension::of($record);

        if ($suspension === null) {
            return [];
        }

        $lengths = static::lengths();

        return [
            'reason' => $suspension->reason,
            ...($lengths === null ? ['until' => $suspension->until] : [
                'length' => $suspension->until === null && in_array(null, $lengths, true)
                    ? self::FOREVER
                    : self::KEEP,
            ]),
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
