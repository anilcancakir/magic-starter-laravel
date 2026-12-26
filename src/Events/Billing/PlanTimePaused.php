<?php

namespace AnilcanCakir\MagicStarter\Events\Billing;

/**
 * Fires when: running months went back to waiting behind a subscription or a grant.
 */
final class PlanTimePaused extends BillingOutcomeEvent {}
