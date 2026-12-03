<?php

namespace AnilcanCakir\MagicStarter\Tests\Support;

use AnilcanCakir\MagicStarter\Support\DeviceCodeConfig;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Laravel merges a published config one level deep, so a host's partial `device_code` block drops every key it
 * leaves out. Each number falls back to its shipped default rather than reading as zero.
 */
final class DeviceCodeConfigTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: Closure(): int, 2: int}>
     */
    public static function readers(): array
    {
        return [
            'code_ttl' => ['code_ttl', DeviceCodeConfig::codeTtl(...), 600],
            'interval' => ['interval', DeviceCodeConfig::interval(...), 5],
            'slow_down_step' => ['slow_down_step', DeviceCodeConfig::slowDownStep(...), 5],
            'token_lifetime_minutes' => [
                'token_lifetime_minutes',
                DeviceCodeConfig::tokenLifetimeMinutes(...),
                129600,
            ],
        ];
    }

    /**
     * @param  Closure(): int  $read
     */
    #[DataProvider('readers')]
    public function test_a_missing_key_reads_as_its_default(string $key, Closure $read, int $default): void
    {
        config()->set('magic-starter.device_code', [
            'verification_uri' => 'https://example.test/tv',
        ]);

        $this->assertSame($default, $read());
    }

    /**
     * @param  Closure(): int  $read
     */
    #[DataProvider('readers')]
    public function test_null_zero_and_negative_read_as_the_default(string $key, Closure $read, int $default): void
    {
        foreach ([null, 0, -3, '0'] as $unusable) {
            config()->set("magic-starter.device_code.{$key}", $unusable);

            $this->assertSame($default, $read(), "{$key} as " . var_export($unusable, true));
        }
    }

    /**
     * @param  Closure(): int  $read
     */
    #[DataProvider('readers')]
    public function test_a_positive_override_wins(string $key, Closure $read, int $default): void
    {
        config()->set("magic-starter.device_code.{$key}", 17);
        $this->assertSame(17, $read());

        // An env value arrives as a string.
        config()->set("magic-starter.device_code.{$key}", '23');
        $this->assertSame(23, $read());
    }
}
