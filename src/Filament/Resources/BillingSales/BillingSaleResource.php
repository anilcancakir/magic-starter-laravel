<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\BillingSales;

use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSaleKind;
use AnilcanCakir\MagicStarter\Filament\AdminNavigationGroup;
use AnilcanCakir\MagicStarter\Filament\Resources\BillingSales\Pages\ListBillingSales;
use AnilcanCakir\MagicStarter\Filament\Resources\MagicStarterResource;
use AnilcanCakir\MagicStarter\Filament\Support\BillingAuthorization;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\BillingSale;
use AnilcanCakir\MagicStarter\Support\Currency;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * The sales record, read-only and list-only. Unlike the billing history it shows money, so only an admin who
 * may see billing reaches it ({@see BillingAuthorization}).
 *
 * A row names its subject by model name and key alone, so a deleted account is no more readable through it
 * than through the billing history.
 */
class BillingSaleResource extends MagicStarterResource
{
    /**
     * Shown for a column a row does not carry: a trial or a switched-off renewal has no amount.
     */
    protected const ABSENT = '-';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyDollar;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Billing;

    protected static ?int $navigationSort = 25;

    protected static function resolveModel(): string
    {
        return MagicStarter::billingSaleModel();
    }

    public static function canAccess(): bool
    {
        $admin = Filament::auth()->user();

        return $admin !== null && BillingAuthorization::allows($admin);
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('magic-starter::admin_misc.billing_sales.navigation_label');
    }

    public static function getModelLabel(): string
    {
        return (string) __('magic-starter::admin_misc.billing_sales.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return (string) __('magic-starter::admin_misc.billing_sales.plural_model_label');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('occurred_at')
                    ->label(__('magic-starter::admin_misc.billing_sales.columns.occurred_at'))
                    ->dateTime()
                    ->sinceTooltip()
                    ->sortable(),
                TextColumn::make('kind')
                    ->label(__('magic-starter::admin_misc.billing_sales.columns.kind'))
                    ->badge()
                    ->formatStateUsing(static fn (BillingSaleKind $state): string => $state->value)
                    ->color(static fn (BillingSaleKind $state): string => $state === BillingSaleKind::REFUND
                        ? 'danger'
                        : 'gray'),
                TextColumn::make('provider')
                    ->label(__('magic-starter::admin_misc.billing_sales.columns.provider'))
                    ->formatStateUsing(static fn (BillingProvider $state): ?string => $state->label()),
                TextColumn::make('billable')
                    ->label(__('magic-starter::admin_misc.billing_sales.columns.billable'))
                    ->state(static fn (BillingSale $record): string => class_basename($record->billable_type)
                        . ' ' . $record->billable_id)
                    ->tooltip(static fn (BillingSale $record): string => $record->billable_type)
                    ->searchable(['billable_type', 'billable_id']),
                TextColumn::make('product_id')
                    ->label(__('magic-starter::admin_misc.billing_sales.columns.product'))
                    ->description(static fn (BillingSale $record): ?string => $record->product_key)
                    ->placeholder(static::ABSENT)
                    ->searchable(['product_id', 'product_key']),
                TextColumn::make('gross_minor')
                    ->label(__('magic-starter::admin_misc.billing_sales.columns.gross'))
                    ->formatStateUsing(static fn (int $state, BillingSale $record): string => Currency::display(
                        $state,
                        (string) $record->currency,
                    ))
                    ->placeholder(static::ABSENT),
                IconColumn::make('sandbox')
                    ->label(__('magic-starter::admin_misc.billing_sales.columns.sandbox'))
                    ->boolean(),
                TextColumn::make('transaction_id')
                    ->label(__('magic-starter::admin_misc.billing_sales.columns.transaction_id'))
                    ->fontFamily(FontFamily::Mono)
                    ->searchable(),
            ])
            ->filters([
                SelectFilter::make('kind')
                    ->label(__('magic-starter::admin_misc.billing_sales.filters.kind'))
                    ->options(static::enumOptions(BillingSaleKind::cases())),
                SelectFilter::make('provider')
                    ->label(__('magic-starter::admin_misc.billing_sales.filters.provider'))
                    ->options(static::enumOptions(BillingProvider::cases())),
                TernaryFilter::make('sandbox')
                    ->label(__('magic-starter::admin_misc.billing_sales.filters.sandbox')),
                Filter::make('occurred_at')
                    ->schema([
                        DatePicker::make('occurred_from')
                            ->label(__('magic-starter::admin_misc.billing_sales.filters.occurred_from')),
                        DatePicker::make('occurred_until')
                            ->label(__('magic-starter::admin_misc.billing_sales.filters.occurred_until')),
                    ])
                    ->query(static fn (Builder $query, array $data): Builder => $query
                        ->when($data['occurred_from'] ?? null, static fn (Builder $sales, string $day): Builder => $sales
                            ->where('occurred_at', '>=', Carbon::parse($day)->startOfDay()))
                        ->when($data['occurred_until'] ?? null, static fn (Builder $sales, string $day): Builder => $sales
                            ->where('occurred_at', '<=', Carbon::parse($day)->endOfDay()))),
            ])
            ->defaultSort('occurred_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBillingSales::route('/'),
        ];
    }

    /**
     * Filter options keyed and labelled by the stored value, as the billing history's are.
     *
     * @param  list<BackedEnum>  $cases
     * @return array<string, string>
     */
    protected static function enumOptions(array $cases): array
    {
        $values = array_map(static fn (BackedEnum $case): string => (string) $case->value, $cases);

        return array_combine($values, $values);
    }
}
