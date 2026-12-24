<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Http\Middleware\EnforceSuspension;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTokenUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\SanctumServiceProvider;

/**
 * Without the feature nothing is refused, with the columns there and filled or never migrated.
 */
final class AccountSuspensionDisabledTest extends TestCase
{
    /**
     * @param  \Illuminate\Foundation\Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            SanctumServiceProvider::class,
            MagicStarterServiceProvider::class,
        ];
    }

    /**
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', []);
        $app['config']->set('auth.providers.users.model', ConcreteTokenUser::class);
        $app['config']->set('magic-starter.models.user', ConcreteTokenUser::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(ConcreteTokenUser::class);

        foreach (['create_users_table.php', 'create_personal_access_tokens_table.php'] as $file) {
            (require __DIR__ . '/../../database/migrations/' . $file)->up();
        }

        Route::get('/feed', static fn () => response()->json(['read' => true]))
            ->middleware(['auth:sanctum', EnforceSuspension::class]);
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_the_middleware_alias_is_not_registered(): void
    {
        $this->assertArrayNotHasKey('not-suspended', $this->app->make(Router::class)->getMiddleware());
    }

    public function test_an_install_without_the_columns_changes_nothing(): void
    {
        $this->withToken($this->member()->createToken('phone')->plainTextToken);

        $this->getJson('/feed')->assertOk();
        $this->getJson('/auth/user')->assertOk()->assertJsonMissingPath('data.suspension');
    }

    public function test_a_row_suspended_before_the_feature_was_turned_off_is_not_refused(): void
    {
        (require __DIR__ . '/../../database/migrations/add_suspension_columns_to_users_table.php')->up();
        $member = $this->member();
        $member->forceFill(['suspended_at' => now(), 'suspension_reason' => 'spam'])->save();

        $this->withToken($member->createToken('phone')->plainTextToken);

        $this->getJson('/feed')->assertOk();
        $this->getJson('/auth/user')->assertOk()->assertJsonMissingPath('data.suspension');
    }

    private function member(): ConcreteTokenUser
    {
        return ConcreteTokenUser::query()->create([
            'name' => 'Member',
            'email' => 'member@example.test',
            'password' => 'secret',
        ]);
    }
}
