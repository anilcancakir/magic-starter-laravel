<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\Billing\RelationManagers;

use AnilcanCakir\MagicStarter\Contracts\EarnsPlanTime;
use AnilcanCakir\MagicStarter\Enums\PlanTimeEndReason;
use AnilcanCakir\MagicStarter\Filament\Support\BillingAuthorization;
use AnilcanCakir\MagicStarter\Filament\Support\BillingFormFields;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Models\BillingPlanTime;
use AnilcanCakir\MagicStarter\Support\BillingCatalogue;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * A billable's local trial and earned months, with the one thing staff may do
 * to them: take one that has not run out back, with a reason.
 *
 * The take-back goes through {@see EarnsPlanTime} and is shown only to an admin
 * {@see BillingAuthorization} allows.
 */
class PlanTimeRelationManager extends RelationManager
{
    protected static string $relationship = 'billingPlanTime';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedClock;

    /**
     * Fixed on, like the Billing tab: the panel is the gate, and there is no
     * relation on the owner for a policy lookup.
     */
    public static function shouldSkipAuthorization(): bool
    {
        return true;
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return (string) __('magic-starter::admin_billing.plan_time.title');
    }

    /**
     * Built like the Billing tab's history: the owner needs no relation, and
     * the string key is compared as a string.
     *
     * @return HasMany<BillingPlanTime, Model>
     */
    public function getRelationship(): HasMany
    {
        $owner = $this->getOwnerRecord();
        $rows = BillingPlanTime::forBillable($owner);

        return Relation::noConstraints(
            static fn (): HasMany => new HasMany($rows, $owner, 'billable_id', $owner->getKeyName()),
        );
    }

    public function table(Table $table): Table
    {
        $key = 'magic-starter::admin_billing.plan_time';

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('kind')
                    ->label(__("{$key}.kind"))
                    ->state(static fn (BillingPlanTime $record): string => __("{$key}.kinds.{$record->kind->value}")),
                TextColumn::make('plan')
                    ->label(__('magic-starter::admin_billing.fields.plan'))
                    ->formatStateUsing(static fn (string $state): string => BillingCatalogue::tierName($state)),
                TextColumn::make('state')
                    ->label(__("{$key}.state"))
                    ->badge()
                    ->state(static fn (BillingPlanTime $record): string => __(
                        "{$key}.states." . static::stateOf($record),
                    )),
                TextColumn::make('starts_at')
                    ->label(__("{$key}.starts_at"))
                    ->dateTime()
                    ->placeholder('-'),
                TextColumn::make('ends_at')
                    ->label(__("{$key}.ends_at"))
                    ->dateTime()
                    ->placeholder('-'),
                TextColumn::make('reason')
                    ->label(__('magic-starter::admin_billing.fields.reason'))
                    ->wrap(),
            ])
            ->recordActions([
                $this->takeBackAction(),
            ]);
    }

    protected function takeBackAction(): Action
    {
        $key = 'magic-starter::admin_billing.plan_time.take_back';

        return Action::make('takeBack')
            ->label(__("{$key}.label"))
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__("{$key}.heading"))
            ->modalDescription(__("{$key}.description"))
            ->successNotificationTitle(__("{$key}.success"))
            ->visible(static function (BillingPlanTime $record): bool {
                $admin = Filament::auth()->user();

                return $admin !== null && BillingAuthorization::allows($admin) && $record->isUnfinished();
            })
            ->schema([
                BillingFormFields::reason(),
            ])
            ->action(function (Action $action, BillingPlanTime $record, array $data): void {
                $actor = Filament::auth()->user() ?? throw new AuthenticationException;
                $reason = (string) $data['reason'];

                ContractAction::run(
                    $action,
                    static function () use ($actor, $record, $reason): void {
                        app(EarnsPlanTime::class)->takeBack($actor, $record, $reason);
                    },
                    'billing.plan_time_taken_back',
                    $this->getOwnerRecord(),
                    [
                        'plan_time_id' => $record->getKey(),
                        'reason' => $reason,
                    ],
                );

                $action->success();
            });
    }

    /**
     * `waiting`, `running`, `ran`, `superseded` or `revoked`, by the clock.
     */
    protected static function stateOf(BillingPlanTime $record): string
    {
        if ($record->end_reason !== null) {
            return $record->end_reason->value;
        }

        if ($record->ends_at !== null && ! $record->ends_at->isFuture()) {
            return PlanTimeEndReason::RAN->value;
        }

        return $record->starts_at !== null && ! $record->starts_at->isFuture() ? 'running' : 'waiting';
    }
}
