<?php

namespace AnilcanCakir\MagicStarter\Tests\Console;

use AnilcanCakir\MagicStarter\Console\ExpireBillingGrantsCommand;
use AnilcanCakir\MagicStarter\Console\PruneAiRunsCommand;
use AnilcanCakir\MagicStarter\Console\PruneAuditsCommand;
use AnilcanCakir\MagicStarter\Console\PruneBillingRecordsCommand;
use AnilcanCakir\MagicStarter\Console\PruneMailSendsCommand;
use AnilcanCakir\MagicStarter\Console\PrunePendingSignUpsCommand;
use AnilcanCakir\MagicStarter\Console\PruneSocialLinkConfirmationsCommand;
use AnilcanCakir\MagicStarter\Console\PruneSupportArticleImagesCommand;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\PersonalAccessToken;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Support\Collection;
use Illuminate\Support\ProcessUtils;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The nine package-scheduled maintenance tasks take their time of day from `magic-starter.schedule.<key>`, one cron
 * expression each, and fall back to the shipped default when the key is missing: `mergeConfigFrom` is a shallow
 * merge, so a host that published the config before the block existed has no `schedule` key at all.
 */
final class ScheduledTaskTimesTest extends TestCase
{
    /** The entry's name; the command itself is Laravel's `model:prune`. */
    private const IDLE_TOKENS = 'magic-starter idle tokens prune';

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set([
            'magic-starter.features' => [
                Features::audit(),
                Features::aiRuns(),
                Features::billing(),
                Features::support(),
                Features::pendingSignUp(),
                Features::socialLogin(),
                Features::socialLinkConfirmation(),
            ],
            'magic-starter.billing' => BillingManifestCommandTest::billing(),
            'magic-starter.support.articles.enabled' => true,
            'magic-starter.token_idle_minutes' => 60,
        ]);
    }

    /**
     * @return array<string, array{string, string, string, string, bool}>
     */
    public static function tasks(): array
    {
        return [
            'audit prune' => [PruneAuditsCommand::NAME, 'audit_prune', '0 0 * * *', '20 5 * * *', false],
            'mail prune sends' => [PruneMailSendsCommand::NAME, 'mail_prune_sends', '0 0 * * *', '20 5 * * *', false],
            'billing prune' => [PruneBillingRecordsCommand::NAME, 'billing_prune', '0 0 * * *', '20 5 * * *', true],
            'support article images prune' => [
                PruneSupportArticleImagesCommand::NAME,
                'support_article_images_prune',
                '0 0 * * *',
                '20 5 * * *',
                true,
            ],
            'ai runs prune' => [PruneAiRunsCommand::NAME, 'ai_runs_prune', '0 * * * *', '25 * * * *', false],
            'billing expire grants' => [
                ExpireBillingGrantsCommand::NAME,
                'billing_expire_grants',
                '0 * * * *',
                '25 * * * *',
                true,
            ],
            'pending sign-up prune' => [
                PrunePendingSignUpsCommand::NAME,
                'pending_sign_up_prune',
                '0 * * * *',
                '25 * * * *',
                false,
            ],
            'social link prune' => [
                PruneSocialLinkConfirmationsCommand::NAME,
                'social_link_prune',
                '0 * * * *',
                '25 * * * *',
                false,
            ],
            'idle tokens prune' => [self::IDLE_TOKENS, 'idle_tokens_prune', '0 0 * * *', '20 5 * * *', true],
        ];
    }

    public function test_the_idle_tokens_prune_runs_for_the_model_sanctum_uses(): void
    {
        $this->assertStringEndsWith(
            'model:prune --model=' . ProcessUtils::escapeArgument(PersonalAccessToken::class),
            (string) $this->scheduled(self::IDLE_TOKENS)->command,
        );
    }

    public function test_the_idle_tokens_prune_is_not_scheduled_while_no_idle_limit_applies(): void
    {
        config(['magic-starter.token_idle_minutes' => null]);
        $this->assertNotScheduled(self::IDLE_TOKENS);

        config([
            'magic-starter.token_idle_minutes' => 60,
            'sanctum.last_used_at' => false,
        ]);
        $this->assertNotScheduled(self::IDLE_TOKENS);
    }

    public function test_a_token_model_without_the_idle_rule_is_never_pruned(): void
    {
        Sanctum::usePersonalAccessTokenModel(SanctumPersonalAccessToken::class);

        $this->assertNotScheduled(self::IDLE_TOKENS);
    }

    #[DataProvider('tasks')]
    public function test_the_default_expression_is_unchanged(
        string $command,
        string $key,
        string $default,
    ): void {
        $this->assertSame($default, config("magic-starter.schedule.{$key}"));
        $this->assertSame($default, $this->scheduled($command)->expression);
    }

    #[DataProvider('tasks')]
    public function test_a_configured_expression_is_used(
        string $command,
        string $key,
        string $default,
        string $configured,
    ): void {
        config(["magic-starter.schedule.{$key}" => $configured]);

        $this->assertSame($configured, $this->scheduled($command)->expression);
    }

    #[DataProvider('tasks')]
    public function test_a_host_config_without_the_schedule_block_falls_back_to_the_default(
        string $command,
        string $key,
        string $default,
    ): void {
        config(['magic-starter.schedule' => null]);

        $this->assertSame($default, $this->scheduled($command)->expression);
    }

    #[DataProvider('tasks')]
    public function test_an_unusable_value_falls_back_to_the_default(
        string $command,
        string $key,
        string $default,
    ): void {
        foreach (['', '   ', null, 15, ['5 * * * *']] as $unusable) {
            config(["magic-starter.schedule.{$key}" => $unusable]);

            $this->assertSame($default, $this->scheduled($command)->expression);
        }
    }

    #[DataProvider('tasks')]
    public function test_an_invalid_expression_fails_loudly_instead_of_being_replaced(
        string $command,
        string $key,
    ): void {
        config(["magic-starter.schedule.{$key}" => 'not a cron expression']);

        $event = $this->scheduled($command);

        $this->assertSame('not a cron expression', $event->expression);

        $this->expectException(InvalidArgumentException::class);

        $event->isDue($this->app);
    }

    #[DataProvider('tasks')]
    public function test_the_overlap_and_one_server_guards_are_kept(
        string $command,
        string $key,
        string $default,
        string $configured,
        bool $onOneServer,
    ): void {
        config(["magic-starter.schedule.{$key}" => $configured]);

        $event = $this->scheduled($command);

        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame($onOneServer, $event->onOneServer);
    }

    private function scheduled(string $command): ScheduledEvent
    {
        $events = $this->entriesNamed($command);

        $this->assertCount(1, $events, "Expected one scheduled entry for [{$command}].");

        return $events->first();
    }

    private function assertNotScheduled(string $command): void
    {
        $this->assertCount(0, $this->entriesNamed($command), "Expected no scheduled entry for [{$command}].");
    }

    /**
     * The scheduler is rebuilt so an entry is registered against the config this test set.
     *
     * @return Collection<int, ScheduledEvent>
     */
    private function entriesNamed(string $command): Collection
    {
        $this->app->forgetInstance(Schedule::class);

        return collect($this->app->make(Schedule::class)->events())
            ->filter(fn (ScheduledEvent $event): bool => $event->description === $command)
            ->values();
    }
}
