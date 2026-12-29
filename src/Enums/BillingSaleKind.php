<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * What one row of the sales record says happened, as `billing_sales.kind` stores it.
 *
 * {@see self::TRIAL_STARTED} and {@see self::AUTO_RENEW_OFF} move no money, so their rows carry no amount.
 */
enum BillingSaleKind: string
{
    case FIRST_PURCHASE = 'first_purchase';
    case RENEWAL = 'renewal';
    case ONE_OFF_PURCHASE = 'one_off_purchase';
    case REFUND = 'refund';
    case TRIAL_STARTED = 'trial_started';
    case TRIAL_CONVERTED = 'trial_converted';
    case AUTO_RENEW_OFF = 'auto_renew_off';

    /**
     * The part of a row's key that says what it is. Every way money comes in is one `purchase`, so the same
     * transaction read by a delivery and by a sweep is one row whichever kind each of them would name.
     */
    public function keyFamily(): string
    {
        return match ($this) {
            self::FIRST_PURCHASE,
            self::RENEWAL,
            self::ONE_OFF_PURCHASE,
            self::TRIAL_CONVERTED => 'purchase',
            default => $this->value,
        };
    }
}
