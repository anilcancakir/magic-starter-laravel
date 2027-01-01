<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\AiTasks;

use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskLimits;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class AiTaskRegistryTest extends AiTaskTestCase
{
    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function mistakes(): array
    {
        return [
            'blank key' => [['key' => ' ']],
            'key with a slash' => [['key' => 'photo/estimate']],
            'long key' => [['key' => str_repeat('k', 101)]],
            'taken key in another case' => [['key' => 'DIGEST']],
            'default above its cap' => [['limits' => new AiTaskLimits(maxSteps: 6), 'caps' => new AiTaskLimits(maxSteps: 5)]],
            'default without a cap' => [['limits' => new AiTaskLimits(maxTokens: 6)]],
            'cap without a default' => [['caps' => new AiTaskLimits(maxTokens: 6)]],
            'cost that is no decimal' => [[
                'limits' => new AiTaskLimits(maxRunCostUsd: '1e-3'),
                'caps' => new AiTaskLimits(maxRunCostUsd: '1'),
            ]],
            'schedule that does not parse' => [['schedule' => 'every day']],
            'schedule of a task that takes none' => [['schedule' => '0 10 * * *', 'schedulable' => false]],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[DataProvider('mistakes')]
    public function test_a_mistake_of_the_task_itself_fails_at_boot(array $arguments): void
    {
        $this->define();

        $this->expectException(InvalidArgumentException::class);

        app(AiTaskRegistry::class)->define(...[
            'key' => 'other',
            'label' => 'Other',
            'description' => 'Other.',
            ...$arguments,
        ]);
    }

    public function test_prompt_and_model_default_to_the_task_key_once_something_is_registered_under_it(): void
    {
        $this->define();
        $registry = app(AiTaskRegistry::class);
        $task = $registry->get('digest');

        $this->assertNull($registry->promptKey($task));
        $this->assertNull($registry->modelKey($task));

        app(PromptRegistry::class)->define('digest', 'Digest', static fn (): string => 'Body', static fn (): string => '');

        $this->assertSame('digest', $registry->promptKey($task));
        $this->assertSame([], $registry->faults($task));
    }

    public function test_a_part_nobody_registered_is_a_fault_of_that_task_alone(): void
    {
        $this->define();
        app(AiTaskRegistry::class)->define(
            key: 'broken',
            label: 'Broken',
            description: 'Broken.',
            prompt: 'no.prompt',
            model: 'no.model',
            switch: 'no.switch',
            covers: ['no.task'],
        );
        $registry = app(AiTaskRegistry::class);

        $this->assertSame(
            ['prompt [no.prompt]', 'model [no.model]', 'switch [no.switch]', 'task [no.task]'],
            $registry->faults($registry->get('broken')),
        );
        $this->assertSame([], $registry->faults($registry->get('digest')));
    }

    public function test_a_run_belongs_to_the_task_of_its_name_else_to_the_one_that_covers_it(): void
    {
        $this->define('batch', covers: ['digest']);
        $registry = app(AiTaskRegistry::class);

        $this->assertSame('batch', $registry->taskOf('digest')?->key);

        $this->define('digest');

        $this->assertSame('digest', $registry->taskOf('digest')?->key);
        $this->assertNull($registry->taskOf('unknown'));
    }
}
