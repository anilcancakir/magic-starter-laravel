<?php

namespace AnilcanCakir\MagicStarter\Tests\Models;

use AnilcanCakir\MagicStarter\Models\PersonalAccessToken;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

final class PersonalAccessTokenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * A bearer of `999|x` used to reach PostgreSQL as `where id = '999'` against a
     * uuid column, which throws SQLSTATE 22P02 and answered 500 instead of 401.
     */
    public function test_a_prefix_that_is_no_uuid_names_no_token_and_queries_nothing(): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        foreach (['999|bogus', '|bogus', 'abc|'] as $bearer) {
            $this->assertNull(PersonalAccessToken::findToken($bearer));
        }

        $this->assertSame(0, $queries);
    }

    /**
     * Under integer keys Sanctum only checks the prefix is digits, so a value
     * past bigint reached PostgreSQL as SQLSTATE 22003 and answered 500.
     */
    public function test_an_integer_prefix_past_bigint_names_no_token(): void
    {
        config(['magic-starter.use_uuids' => false]);
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->assertNull(PersonalAccessToken::findToken('99999999999999999999|bogus'));
        $this->assertSame(0, $queries);
    }

    public function test_a_uuid_prefix_still_finds_its_token(): void
    {
        $token = PersonalAccessToken::query()->forceCreate([
            'tokenable_type' => 'user',
            'tokenable_id' => (string) Str::uuid(),
            'name' => 'device',
            'token' => hash('sha256', 'plain-secret'),
            'abilities' => ['*'],
        ]);

        $this->assertTrue($token->is(PersonalAccessToken::findToken("{$token->id}|plain-secret")));
        $this->assertNull(PersonalAccessToken::findToken("{$token->id}|wrong-secret"));
    }

    // ------------------------------------------------------------------
    // The idle limit
    // ------------------------------------------------------------------

    public function test_a_token_is_idle_only_once_its_last_use_is_older_than_the_limit(): void
    {
        config(['magic-starter.token_idle_minutes' => 60]);
        $this->freezeSecond();
        $token = $this->token(created: now()->subYear(), used: now());

        $this->travel(60)->minutes();
        $this->assertFalse($token->isIdle());
        $this->assertSame(0, PersonalAccessToken::query()->idle()->count());
        $this->assertTrue($token->is(PersonalAccessToken::findToken("{$token->id}|plain-secret")));

        $this->travel(1)->seconds();
        $this->assertTrue($token->isIdle());
        $this->assertSame(1, PersonalAccessToken::query()->idle()->count());
        $this->assertNull(PersonalAccessToken::findToken("{$token->id}|plain-secret"));
    }

    public function test_a_token_that_was_never_used_counts_from_its_creation(): void
    {
        config(['magic-starter.token_idle_minutes' => 60]);

        $this->assertTrue($this->token(created: now()->subMinutes(61))->isIdle());
        $this->assertFalse($this->token(created: now()->subMinutes(59))->isIdle());
        $this->assertSame(1, PersonalAccessToken::query()->idle()->count());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unsetLimits(): array
    {
        return [
            'null' => [null],
            'an empty env var' => [''],
            'zero' => [0],
            'a zero string' => ['0'],
            'a negative number' => [-5],
            'not a number' => ['soon'],
        ];
    }

    #[DataProvider('unsetLimits')]
    public function test_an_unset_limit_leaves_every_token_alone(mixed $limit): void
    {
        config(['magic-starter.token_idle_minutes' => $limit]);

        $this->assertNoLimitApplies();
    }

    public function test_the_limit_is_off_by_default_and_for_a_published_config_without_the_key(): void
    {
        $this->assertNull(config('magic-starter.token_idle_minutes'));
        $this->assertNoLimitApplies();

        config(['magic-starter' => Arr::except(config('magic-starter'), ['token_idle_minutes'])]);

        $this->assertNoLimitApplies();
    }

    /**
     * Without `last_used_at` every token reads as never used, so the limit
     * would sign out the people who use the app every day.
     */
    public function test_the_limit_is_off_while_sanctum_does_not_track_the_last_use(): void
    {
        config([
            'magic-starter.token_idle_minutes' => 60,
            'sanctum.last_used_at' => false,
        ]);

        $this->assertNoLimitApplies();
    }

    public function test_the_prune_deletes_the_idle_tokens_only(): void
    {
        config(['magic-starter.token_idle_minutes' => 60]);
        $idle = $this->token(created: now()->subYear(), used: now()->subMinutes(61));
        $neverUsed = $this->token(created: now()->subMinutes(61));
        $used = $this->token(created: now()->subYear(), used: now()->subMinutes(5));
        $fresh = $this->token(created: now());

        $this->artisan('model:prune', ['--model' => [PersonalAccessToken::class]])->assertSuccessful();

        $this->assertModelMissing($idle);
        $this->assertModelMissing($neverUsed);
        $this->assertModelExists($used);
        $this->assertModelExists($fresh);
    }

    public function test_a_host_model_that_sets_its_own_limit_applies_it_to_every_path(): void
    {
        $id = $this->token(created: now()->subYear(), used: now()->subMinutes(31))->getKey();
        $hostModel = new class extends PersonalAccessToken
        {
            protected $table = 'personal_access_tokens';

            public static function idleMinutes(): ?int
            {
                return 30;
            }
        };

        $this->assertTrue($hostModel->newQuery()->findOrFail($id)->isIdle());
        $this->assertSame(1, $hostModel->newQuery()->idle()->count());
        $this->assertNull($hostModel::findToken("{$id}|plain-secret"));
    }

    /**
     * No path treats a year-old token as idle: the lookup, the row or the prune.
     */
    private function assertNoLimitApplies(): void
    {
        $token = $this->token(created: now()->subYear());

        $this->assertFalse($token->isIdle());
        $this->assertTrue($token->is(PersonalAccessToken::findToken("{$token->id}|plain-secret")));

        $this->artisan('model:prune', ['--model' => [PersonalAccessToken::class]])->assertSuccessful();

        $this->assertModelExists($token);
        $token->delete();
    }

    private function token(Carbon $created, ?Carbon $used = null): PersonalAccessToken
    {
        // One plain secret for the token a test looks up; the column is unique, so the rest get their own.
        $hash = hash('sha256', 'plain-secret');

        return PersonalAccessToken::query()->forceCreate([
            'tokenable_type' => 'user',
            'tokenable_id' => (string) Str::uuid(),
            'name' => 'device',
            'token' => PersonalAccessToken::query()->where('token', $hash)->exists() ? hash('sha256', Str::random()) : $hash,
            'abilities' => ['*'],
            'last_used_at' => $used,
            'created_at' => $created,
        ]);
    }
}
