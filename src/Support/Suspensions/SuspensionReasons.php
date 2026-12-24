<?php

namespace AnilcanCakir\MagicStarter\Support\Suspensions;

use AnilcanCakir\MagicStarter\Contracts\DescribesSuspension;
use AnilcanCakir\MagicStarter\Enums\SuspensionReason;

/**
 * The reasons of the enum `magic-starter.suspensions.reasons` names, looked up by the stored value.
 *
 * Values are compared as strings, because an enum backed by integers is stored in the same column.
 */
final class SuspensionReasons
{
    /**
     * What `suspensions.reasons` holds, unchecked: the boot refuses anything but a reason enum.
     *
     * The default is load-bearing: `mergeConfigFrom` is a shallow merge, so a published `suspensions`
     * block without the key replaces the package's whole.
     */
    public static function configured(): mixed
    {
        return config('magic-starter.suspensions.reasons', SuspensionReason::class);
    }

    /**
     * Every reason's label by its value, for a select.
     *
     * @return array<int|string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $reason) {
            $options[$reason->value] = $reason->label();
        }

        return $options;
    }

    /**
     * The reason with this value, or null when the enum has none: a value it no longer holds, or no value.
     */
    public static function find(?string $value): ?DescribesSuspension
    {
        foreach (self::cases() as $reason) {
            if ((string) $reason->value === $value) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * @return array<array-key, DescribesSuspension>
     */
    private static function cases(): array
    {
        /** @var class-string<DescribesSuspension> $reasons */
        $reasons = self::configured();

        return $reasons::cases();
    }
}
