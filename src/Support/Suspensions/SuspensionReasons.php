<?php

namespace AnilcanCakir\MagicStarter\Support\Suspensions;

use AnilcanCakir\MagicStarter\Contracts\DescribesSuspension;

/**
 * The reasons of the enum `magic-starter.suspensions.reasons` names, looked up by the stored value.
 *
 * Values are compared as strings, because an enum backed by integers is stored in the same column.
 */
final class SuspensionReasons
{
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
        $reasons = config('magic-starter.suspensions.reasons');

        return $reasons::cases();
    }
}
