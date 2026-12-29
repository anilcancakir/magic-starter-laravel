<?php

namespace AnilcanCakir\MagicStarter\Tests\Support;

use AnilcanCakir\MagicStarter\Enums\SupportMessageKind;
use AnilcanCakir\MagicStarter\Enums\SuspensionReason;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Support\Suspensions\SuspensionReasons;
use AnilcanCakir\MagicStarter\Tests\Fixtures\NumberedSuspensionReason;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The reasons are the app's own, so a wrong class stops the boot instead of the first suspension.
 */
final class SuspensionReasonsTest extends TestCase
{
    public function test_every_default_reason_has_its_own_label_and_sentence_in_each_language(): void
    {
        foreach (['en', 'tr'] as $locale) {
            $this->app->setLocale($locale);

            foreach (SuspensionReason::cases() as $reason) {
                $this->assertStringNotContainsString('magic-starter::', $reason->label());
                $this->assertStringNotContainsString('magic-starter::', $reason->message());
            }
        }

        $this->app->setLocale('en');
        $this->assertSame('Spam', SuspensionReasons::options()['spam']);
    }

    public function test_the_configured_enum_replaces_the_default_set(): void
    {
        config(['magic-starter.suspensions.reasons' => NumberedSuspensionReason::class]);

        $this->assertSame([7 => 'House rules'], SuspensionReasons::options());
        $this->assertSame(NumberedSuspensionReason::HOUSE_RULES, SuspensionReasons::find('7'));
        $this->assertNull(SuspensionReasons::find('spam'));
        $this->assertNull(SuspensionReasons::find(null));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function wrongReasons(): array
    {
        return [
            'no class' => [null],
            'a class that does not exist' => ['App\\Enums\\Missing'],
            'an enum without the sentences' => [SupportMessageKind::class],
            'a class that is no enum' => [self::class],
        ];
    }

    public function test_a_suspension_length_that_is_no_number_of_days_stops_the_boot(): void
    {
        config([
            'magic-starter.features' => [Features::suspensions()],
            'magic-starter.suspensions.lengths' => ['7', 30],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('[magic-starter.suspensions.lengths]');

        (new MagicStarterServiceProvider($this->app))->boot();
    }

    #[DataProvider('wrongReasons')]
    public function test_a_class_that_is_no_reason_enum_stops_the_boot(mixed $reasons): void
    {
        config([
            'magic-starter.features' => [Features::suspensions()],
            'magic-starter.suspensions.reasons' => $reasons,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('[magic-starter.suspensions.reasons]');

        (new MagicStarterServiceProvider($this->app))->boot();
    }

    public function test_a_published_block_without_the_key_keeps_the_default_enum(): void
    {
        config([
            'magic-starter.features' => [Features::suspensions()],
            'magic-starter.suspensions' => ['open_routes' => ['account.export']],
        ]);

        (new MagicStarterServiceProvider($this->app))->boot();

        $this->assertSame('Spam', SuspensionReasons::options()['spam']);
        $this->assertSame(SuspensionReason::SPAM, SuspensionReasons::find('spam'));
    }

    public function test_the_class_is_not_checked_with_the_feature_off(): void
    {
        config(['magic-starter.features' => [], 'magic-starter.suspensions.reasons' => null]);

        (new MagicStarterServiceProvider($this->app))->boot();

        $this->assertFalse(Features::hasSuspensionFeatures());
    }
}
