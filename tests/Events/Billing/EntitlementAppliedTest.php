<?php

namespace AnilcanCakir\MagicStarter\Tests\Events\Billing;

use AnilcanCakir\MagicStarter\Enums\BillingEventType;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Events\Billing\EntitlementApplied;
use AnilcanCakir\MagicStarter\Models\BillingEvent;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Locks the two conversion edges a host reads off an `entitlement_applied` row: the first paid activation and the
 * start of a trial, as the before and after snapshots and the `cross_rail` flag tell them.
 */
class EntitlementAppliedTest extends TestCase
{
    /**
     * @return iterable<string, array{0: ?array<string, ?string>, 1: array<string, string>, 2: bool, 3: bool}>
     */
    public static function startsPayingCases(): iterable
    {
        yield 'a first card payment' => [self::state(null, null), self::state('active', 'stripe'), false, true];
        yield 'a first store payment' => [self::state('none', 'none'), self::state('active', 'app_store'), false, true];
        yield 'a trial that converts' => [self::state('trialing', 'stripe'), self::state('active', 'stripe'), false, true];
        yield 'a return after a cancel' => [self::state('canceled', 'stripe'), self::state('active', 'stripe'), false, true];
        yield 'a payment during an open grant' => [
            self::state('active', 'manual'),
            self::state('active', 'stripe'),
            true,
            true,
        ];
        yield 'a payment after an expired grant' => [
            self::state('expired', 'manual'),
            self::state('active', 'play_store'),
            false,
            true,
        ];
        yield 'an operator grant' => [self::state('none', 'none'), self::state('active', 'manual'), false, false];
        yield 'a grant over a lapsed card' => [
            self::state('canceled', 'stripe'),
            self::state('active', 'manual'),
            false,
            false,
        ];
        yield 'a subscriber moving rails' => [
            self::state('active', 'stripe'),
            self::state('active', 'app_store'),
            true,
            false,
        ];
        yield 'a recovered payment' => [self::state('past_due', 'stripe'), self::state('active', 'stripe'), false, false];
        yield 'a renewal after grace' => [self::state('grace', 'app_store'), self::state('active', 'app_store'), false, false];
        yield 'a trial start' => [self::state('none', 'none'), self::state('trialing', 'stripe'), false, false];
        yield 'an unreadable stored row' => [null, self::state('active', 'stripe'), false, false];
    }

    /**
     * @return iterable<string, array{0: ?array<string, ?string>, 1: array<string, string>, 2: bool, 3: bool}>
     */
    public static function startsTrialCases(): iterable
    {
        yield 'a first trial' => [self::state('none', 'none'), self::state('trialing', 'stripe'), false, true];
        yield 'a store trial after a grant' => [
            self::state('active', 'manual'),
            self::state('trialing', 'app_store'),
            true,
            true,
        ];
        yield 'a trial already running' => [
            self::state('trialing', 'stripe'),
            self::state('trialing', 'stripe'),
            false,
            false,
        ];
        yield 'a trialing subscriber moving rails' => [
            self::state('active', 'stripe'),
            self::state('trialing', 'play_store'),
            true,
            false,
        ];
        yield 'a paid activation' => [self::state('none', 'none'), self::state('active', 'stripe'), false, false];
        yield 'an unreadable stored row' => [null, self::state('trialing', 'stripe'), false, false];
    }

    /**
     * @param  array<string, ?string>|null  $before
     * @param  array<string, string>  $after
     */
    #[DataProvider('startsPayingCases')]
    public function test_it_tells_the_first_paid_activation(
        ?array $before,
        array $after,
        bool $crossRail,
        bool $expected,
    ): void {
        $this->assertSame($expected, $this->applied($before, $after, $crossRail)->startsPaying());
    }

    /**
     * @param  array<string, ?string>|null  $before
     * @param  array<string, string>  $after
     */
    #[DataProvider('startsTrialCases')]
    public function test_it_tells_the_start_of_a_trial(
        ?array $before,
        array $after,
        bool $crossRail,
        bool $expected,
    ): void {
        $this->assertSame($expected, $this->applied($before, $after, $crossRail)->startsTrial());
    }

    public function test_the_paid_rails_are_the_card_and_the_stores(): void
    {
        $this->assertSame(
            [
                BillingProvider::STRIPE,
                BillingProvider::APP_STORE,
                BillingProvider::PLAY_STORE,
            ],
            array_values(array_filter(
                BillingProvider::cases(),
                fn (BillingProvider $provider): bool => $provider->isPaid(),
            )),
        );
    }

    /**
     * @return array<string, ?string>
     */
    private static function state(?string $status, ?string $provider): array
    {
        return [
            'plan' => 'pro',
            'plan_status' => $status,
            'plan_provider' => $provider,
        ];
    }

    /**
     * @param  array<string, ?string>|null  $before
     * @param  array<string, string>  $after
     */
    private function applied(?array $before, array $after, bool $crossRail): EntitlementApplied
    {
        $record = new BillingEvent;
        $record->forceFill([
            'type' => BillingEventType::ENTITLEMENT_APPLIED,
            'properties' => [
                'before' => $before,
                'after' => $after,
                'changed' => [
                    'plan_status',
                ],
                'direction' => 'none',
                'cross_rail' => $crossRail,
            ],
        ]);

        return new EntitlementApplied($record);
    }
}
