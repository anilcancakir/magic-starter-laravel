<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\AiModels;

use AnilcanCakir\MagicStarter\Support\AiModels\ModelDefinition;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Locks what a host's boot-time registration promises: one definition per key,
 * and code defaults that pass the same rules a staff override has to pass.
 */
class ModelRegistryTest extends TestCase
{
    public function test_the_registry_is_one_container_singleton(): void
    {
        $this->assertSame($this->app->make(ModelRegistry::class), $this->app->make(ModelRegistry::class));
    }

    public function test_a_defined_task_answers_its_label_allowed_models_and_defaults(): void
    {
        $defaults = new ModelSettings(model: 'junior', fallback: 'quick', maxTokens: 1500, temperature: 0.2);

        $definition = $this->define($defaults)->get('photo.estimate');

        $this->assertInstanceOf(ModelDefinition::class, $definition);
        $this->assertSame('photo.estimate', $definition->key);
        $this->assertSame('Photo estimate', $definition->label);
        $this->assertSame(['junior', 'quick'], $definition->allowed);
        $this->assertSame($defaults, $definition->defaults);
    }

    public function test_all_answers_every_definition_in_definition_order(): void
    {
        $registry = $this->define(new ModelSettings('junior', null, 1500));
        $registry->define('chat', 'Chat', ['quick'], new ModelSettings('quick', null, 800));

        $this->assertSame(['photo.estimate', 'chat'], array_keys($registry->all()));
    }

    public function test_an_unknown_key_throws_from_get_and_is_null_from_find(): void
    {
        $registry = new ModelRegistry;

        $this->assertNull($registry->find('missing'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No AI task is defined as [missing].');

        $registry->get('missing');
    }

    public function test_defining_a_key_twice_throws(): void
    {
        $registry = $this->define(new ModelSettings('junior', null, 1500));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[photo.estimate] is already defined');

        $registry->define('photo.estimate', 'Again', ['junior'], new ModelSettings('junior', null, 1500));
    }

    /**
     * MySQL compares the `key` columns without case, so two such tasks would share one row.
     */
    public function test_a_key_that_differs_only_by_case_throws(): void
    {
        $registry = $this->define(new ModelSettings('junior', null, 1500));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[Photo.Estimate] is already defined as [photo.estimate]');

        $registry->define('Photo.Estimate', 'Again', ['junior'], new ModelSettings('junior', null, 1500));
    }

    public function test_a_key_longer_than_its_column_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ModelRegistry)->define(
            str_repeat('k', 101),
            'Too long',
            ['junior'],
            new ModelSettings('junior', null, 1500),
        );
    }

    #[DataProvider('unusableModelNames')]
    public function test_an_allowed_model_a_column_cannot_hold_throws(string $model): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[photo.estimate]');

        (new ModelRegistry)->define(
            'photo.estimate',
            'Photo estimate',
            ['junior', $model],
            new ModelSettings('junior', null, 1500),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableModelNames(): array
    {
        return [
            'blank' => [' '],
            'longer than the column' => [str_repeat('m', 129)],
        ];
    }

    #[DataProvider('refusedDefaults')]
    public function test_defaults_that_an_override_could_not_hold_throw_and_name_the_reason(
        ModelSettings $defaults,
        string $reason,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        $this->define($defaults);
    }

    /**
     * @return array<string, array{ModelSettings, string}>
     */
    public static function refusedDefaults(): array
    {
        return [
            'model outside allowed' => [new ModelSettings('senior', null, 1500), 'model_not_allowed'],
            'fallback outside allowed' => [new ModelSettings('junior', 'senior', 1500), 'fallback_not_allowed'],
            'fallback equal to the model' => [new ModelSettings('junior', 'junior', 1500), 'fallback_is_model'],
            'no tokens' => [new ModelSettings('junior', null, 0), 'max_tokens_out_of_range'],
            'tokens over the cap' => [new ModelSettings('junior', null, 32769), 'max_tokens_out_of_range'],
            'temperature below 0' => [new ModelSettings('junior', null, 1500, -0.01), 'temperature_out_of_range'],
            'temperature above 2' => [new ModelSettings('junior', null, 1500, 2.01), 'temperature_out_of_range'],
            'temperature with three decimals' => [
                new ModelSettings('junior', null, 1500, 0.125),
                'temperature_out_of_range',
            ],
            'temperature that is not a number' => [
                new ModelSettings('junior', null, 1500, NAN),
                'temperature_out_of_range',
            ],
        ];
    }

    public function test_the_edges_of_every_bound_are_accepted(): void
    {
        config(['magic-starter.ai_models.max_tokens_cap' => 2000]);

        $registry = new ModelRegistry;
        $registry->define('low', 'Low', ['junior'], new ModelSettings('junior', null, 1, 0.0));
        $registry->define('high', 'High', ['junior'], new ModelSettings('junior', null, 2000, 2.0));

        $this->assertCount(2, $registry->all());
    }

    public function test_a_task_keeps_a_highest_temperature_of_two_until_it_names_its_own(): void
    {
        $this->assertSame(2.0, $this->define(new ModelSettings('junior', null, 1500))->get('photo.estimate')
            ->maxTemperature);

        $registry = new ModelRegistry;
        $registry->define('chat', 'Chat', ['junior'], new ModelSettings('junior', null, 1500, 1.0), maxTemperature: 1);
        $registry->define('plan', 'Plan', ['junior'], new ModelSettings('junior', null, 1500), maxTemperature: null);

        $this->assertSame(1.0, $registry->get('chat')->maxTemperature);
        $this->assertNull($registry->get('plan')->maxTemperature);
    }

    #[DataProvider('defaultsTheHighestTemperatureRefuses')]
    public function test_a_default_the_tasks_highest_temperature_does_not_allow_throws(
        float $temperature,
        ?float $maxTemperature,
        string $reason,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        (new ModelRegistry)->define(
            'photo.estimate',
            'Photo estimate',
            ['junior'],
            new ModelSettings('junior', null, 1500, $temperature),
            $maxTemperature,
        );
    }

    /**
     * @return array<string, array{float, float|null, string}>
     */
    public static function defaultsTheHighestTemperatureRefuses(): array
    {
        return [
            'above it' => [1.01, 1.0, 'temperature_out_of_range'],
            'any, on a task that takes none' => [0.0, null, 'temperature_not_accepted'],
        ];
    }

    #[DataProvider('unusableHighestTemperatures')]
    public function test_a_highest_temperature_the_column_cannot_hold_throws(float $maxTemperature): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[photo.estimate]');

        (new ModelRegistry)->define(
            'photo.estimate',
            'Photo estimate',
            ['junior'],
            new ModelSettings('junior', null, 1500),
            $maxTemperature,
        );
    }

    /**
     * @return array<string, array{float}>
     */
    public static function unusableHighestTemperatures(): array
    {
        return [
            'below 0' => [-0.01],
            'above what the column holds' => [10.0],
            'three decimals' => [0.125],
            'not a number' => [NAN],
        ];
    }

    public function test_a_published_config_without_the_cap_keeps_the_package_one(): void
    {
        config(['magic-starter.ai_models' => []]);

        $this->assertSame(32768, ModelRegistry::maxTokensCap());
    }

    public function test_equal_settings_have_equal_hashes_and_any_changed_value_another_one(): void
    {
        $settings = new ModelSettings(model: 'junior', fallback: 'quick', maxTokens: 1500, temperature: 1);

        $this->assertSame($settings->hash(), (new ModelSettings('junior', 'quick', 1500, 1.00))->hash());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $settings->hash());

        $hashes = array_map(static fn (ModelSettings $other): string => $other->hash(), [
            $settings,
            new ModelSettings('quick', 'junior', 1500, 1),
            new ModelSettings('junior', null, 1500, 1),
            new ModelSettings('junior', 'quick', 1501, 1),
            new ModelSettings('junior', 'quick', 1500, 1.01),
            new ModelSettings('junior', 'quick', 1500, null),
            new ModelSettings('junior', 'quick', 1500, 0),
        ]);

        $this->assertSame($hashes, array_values(array_unique($hashes)));
    }

    private function define(ModelSettings $defaults): ModelRegistry
    {
        $registry = new ModelRegistry;
        $registry->define(
            key: 'photo.estimate',
            label: 'Photo estimate',
            allowed: ['junior', 'quick'],
            defaults: $defaults,
        );

        return $registry;
    }
}
