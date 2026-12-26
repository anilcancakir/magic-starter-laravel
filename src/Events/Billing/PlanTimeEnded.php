<?php

namespace AnilcanCakir\MagicStarter\Events\Billing;

/**
 * Fires when: a trial or an earned month ran out, or a trial was replaced.
 */
final class PlanTimeEnded extends BillingOutcomeEvent {}
