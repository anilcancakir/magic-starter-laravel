<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\ResolvesSupportArticlePlaceholders;
use AnilcanCakir\MagicStarter\Enums\SupportArticleVisibility;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\SupportArticle;
use AnilcanCakir\MagicStarter\Support\SupportAi\Tools\SupportArticleText;
use AnilcanCakir\MagicStarter\Support\SupportArticleBrowser;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\SanctumServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The two routes an in-app help page is drawn from: the public articles by section, and one in full.
 *
 * Both read as the public page's audience. Every hidden case asserts a visible article beside it, so
 * a route that finds nothing at all cannot pass.
 */
#[DefineEnvironment('withArticlesEnabled')]
class SupportArticleBrowseTest extends TestCase
{
    private const SECTIONS = '/support/article-sections';

    /**
     * @param  Application  $app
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
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [
            Features::support(),
        ]);
        $app['config']->set('auth.providers.users.model', ConcreteUser::class);
    }

    /**
     * @param  Application  $app
     */
    protected function withArticlesEnabled($app): void
    {
        $app['config']->set('magic-starter.support.articles.enabled', true);
    }

    /**
     * @param  Application  $app
     */
    protected function withArticlesDisabled($app): void
    {
        $app['config']->set('magic-starter.support.articles.enabled', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique()->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password')->nullable();
            $table->string('current_team_id')->nullable();
            $table->boolean('is_guest')->default(false);
            $table->timestamps();
        });

        $this->migrateArticles();
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_both_routes_need_a_signed_in_user(): void
    {
        $this->article('cancel');

        $this->getJson(self::SECTIONS)->assertUnauthorized();
        $this->getJson('/support/articles/cancel')->assertUnauthorized();
    }

    #[DefineEnvironment('withArticlesDisabled')]
    public function test_neither_route_exists_while_the_knowledge_base_is_off(): void
    {
        $this->article('cancel');
        $this->signIn();

        $this->getJson(self::SECTIONS)->assertNotFound();
        $this->getJson('/support/articles/cancel')->assertNotFound();
    }

    public function test_the_sections_come_back_grouped_and_ordered_without_a_body(): void
    {
        $this->article('teams', section: 'teams', sort: 1);
        $refund = $this->article('refund', section: 'billing', sort: 2);
        $cancel = $this->article('cancel', section: 'billing', sort: 1);
        $this->signIn();

        $response = $this->getJson(self::SECTIONS)->assertOk();

        $this->assertSame(['data'], array_keys($response->json()));
        $this->assertSame([
            'section' => 'billing',
            'articles_count' => 2,
            'articles' => [
                [
                    'id' => $cancel->getKey(),
                    'slug' => 'cancel',
                    'question' => 'About cancel?',
                ],
                [
                    'id' => $refund->getKey(),
                    'slug' => 'refund',
                    'question' => 'About refund?',
                ],
            ],
        ], $response->json('data.0'));
        $this->assertSame(['billing', 'teams'], $response->json('data.*.section'));
        $this->assertStringNotContainsString('Everything about it', (string) $response->getContent());
    }

    public function test_an_empty_knowledge_base_answers_an_empty_list(): void
    {
        $this->signIn();

        $this->getJson(self::SECTIONS)->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_an_article_comes_back_in_full(): void
    {
        $body = "## Cancel\n\nOpen **Billing**.\n\n- [Guide](https://example.com/guide)\n\n<b>Bold</b>";
        $article = $this->article('cancel', section: 'billing', body: $body);
        config()->set('magic-starter.support.articles.public_url', 'https://example.com/help');
        $this->signIn();

        $response = $this->getJson('/support/articles/cancel')->assertOk();

        $this->assertSame([
            'id' => $article->getKey(),
            'slug' => 'cancel',
            'section' => 'billing',
            'question' => 'About cancel?',
            'body' => $body,
            'body_format' => 'markdown',
            'url' => 'https://example.com/help#cancel',
            'related' => [],
        ], $response->json('data'));
    }

    public function test_a_hidden_article_is_in_neither_answer_and_reads_exactly_like_an_unknown_slug(): void
    {
        $this->article('visible');
        $this->article('ai-only', visibility: SupportArticleVisibility::AI_ONLY);
        $this->article('staff-only', visibility: SupportArticleVisibility::STAFF_ONLY);
        $this->article('unpublished', attributes: ['published_at' => null]);
        $this->article('future', attributes: ['published_at' => now()->addDay()]);
        $this->article('draft', attributes: ['locale_state' => ['en' => 'draft']]);
        $this->signIn();

        $this->getJson(self::SECTIONS)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.articles.*.slug', ['visible']);
        $this->getJson('/support/articles/visible')->assertOk()->assertJsonPath('data.related', []);

        $unknown = $this->getJson('/support/articles/unknown')->assertNotFound();

        foreach (['ai-only', 'staff-only', 'unpublished', 'future', 'draft'] as $slug) {
            $hidden = $this->getJson("/support/articles/{$slug}")->assertNotFound();

            $this->assertSame($unknown->getContent(), $hidden->getContent(), $slug);
        }
    }

    public function test_a_future_article_opens_on_time(): void
    {
        $this->article('future', attributes: ['published_at' => now()->addMinutes(10)]);
        $this->signIn();

        $this->getJson('/support/articles/future')->assertNotFound();

        $this->travel(11)->minutes();

        $this->getJson('/support/articles/future')->assertOk();
        $this->getJson(self::SECTIONS)->assertJsonPath('data.0.articles.0.slug', 'future');
    }

    public function test_an_article_named_sections_is_an_article(): void
    {
        $this->article('sections');
        $this->article('article-sections');
        $this->signIn();

        $this->getJson('/support/articles/sections')->assertOk()->assertJsonPath('data.slug', 'sections');
        $this->getJson('/support/articles/article-sections')
            ->assertOk()
            ->assertJsonPath('data.slug', 'article-sections');
    }

    public function test_the_locale_picks_the_text_and_an_unapproved_one_falls_back_to_the_default(): void
    {
        $this->article('translated', sort: 1, attributes: $this->turkish('approved'));
        $this->article('waiting', sort: 2, attributes: $this->turkish('draft'));
        config()->set('magic-starter.support.articles.public_url', [
            'en' => 'https://example.com/faq',
            'tr' => 'https://example.com/tr/faq',
        ]);
        $this->signIn();

        $this->getJson(self::SECTIONS . '?locale=tr')
            ->assertOk()
            ->assertJsonPath('data.0.articles.*.question', ['Nedir?', 'What is it?']);
        $this->getJson(self::SECTIONS)
            ->assertOk()
            ->assertJsonPath('data.0.articles.*.question', ['What is it?', 'What is it?']);
        $this->getJson('/support/articles/translated?locale=tr')
            ->assertOk()
            ->assertJsonPath('data.question', 'Nedir?')
            ->assertJsonPath('data.body', 'Metin.')
            ->assertJsonPath('data.url', 'https://example.com/tr/faq#translated')
            ->assertJsonPath('data.related.0.question', 'What is it?');
        $this->getJson('/support/articles/waiting?locale=tr')
            ->assertOk()
            ->assertJsonPath('data.question', 'What is it?')
            ->assertJsonPath('data.body', 'Text.');
        $this->getJson('/support/articles/translated?locale=')
            ->assertOk()
            ->assertJsonPath('data.question', 'What is it?');
    }

    public function test_an_unknown_or_malformed_locale_is_refused_as_the_suggestions_refuse_it(): void
    {
        $this->article('cancel');
        $this->signIn();

        foreach (['locale=xx', 'locale[]=en', 'locale=' . str_repeat('a', 5000)] as $query) {
            $suggestions = $this->getJson("/support/articles?search=cancel&{$query}")->assertUnprocessable();

            foreach ([self::SECTIONS, '/support/articles/cancel', '/support/articles/unknown'] as $path) {
                $this->assertSame(
                    $suggestions->json(),
                    $this->getJson("{$path}?{$query}")->assertUnprocessable()->json(),
                );
            }
        }
    }

    public function test_the_placeholders_are_filled_and_an_unknown_one_stays_as_written(): void
    {
        $this->article('regions', body: 'From **[[count]]** regions, [[missing]].', attributes: [
            'question' => ['en' => 'Why [[count]] regions?'],
        ]);
        $this->article('other');
        $this->app->instance(ResolvesSupportArticlePlaceholders::class, new class implements ResolvesSupportArticlePlaceholders
        {
            public function resolve(string $markdown, string $locale): string
            {
                return str_replace('[[count]]', "five ({$locale})", $markdown);
            }
        });
        $this->signIn();

        $this->getJson(self::SECTIONS)
            ->assertOk()
            ->assertJsonPath('data.0.articles.0.question', 'Why five (en) regions?');
        $this->getJson('/support/articles/regions')
            ->assertOk()
            ->assertJsonPath('data.question', 'Why five (en) regions?')
            ->assertJsonPath('data.body', 'From **five (en)** regions, [[missing]].');
        $this->getJson('/support/articles/other')
            ->assertOk()
            ->assertJsonPath('data.related.0.question', 'Why five (en) regions?');
    }

    public function test_an_uploaded_image_is_an_absolute_url_and_any_other_destination_stays(): void
    {
        config()->set('filesystems.disks.public.url', 'https://cdn.example.com/files');
        $this->article('chart', body: "![Chart](support-articles/chart.png \"A chart\")\n\n![Two][two]\n\n"
            . "![Far](https://example.org/far.png)\n\n![Up](support-articles/../secret.png)\n\n"
            . "[two]: support-articles/two.png\n");
        $this->signIn();

        $this->getJson('/support/articles/chart')
            ->assertOk()
            ->assertJsonPath('data.body', "![Chart](https://cdn.example.com/files/support-articles/chart.png \"A chart\")\n\n"
                . "![Two][two]\n\n![Far](https://example.org/far.png)\n\n![Up](support-articles/../secret.png)\n\n"
                . "[two]: https://cdn.example.com/files/support-articles/two.png\n");
    }

    public function test_a_question_reads_in_full_on_every_route_and_loses_only_real_tags(): void
    {
        $long = 'Orders ' . str_repeat('a', 247) . '?';
        $this->article('long', sort: 1, attributes: ['question' => ['en' => $long]]);
        $this->article('light', sort: 2, attributes: [
            'question' => ['en' => 'Why are <b title="a > b">orders</b> <5 kg refused <!-- draft --> if 3 < 4<br/>?'],
        ]);
        $light = 'Why are orders <5 kg refused if 3 < 4?';
        $this->signIn();

        $this->assertSame(255, mb_strlen($long));
        $this->getJson(self::SECTIONS)->assertOk()->assertJsonPath('data.0.articles.*.question', [$long, $light]);
        $this->getJson('/support/articles/long')
            ->assertOk()
            ->assertJsonPath('data.question', $long)
            ->assertJsonPath('data.related.0.question', $light);
        $this->getJson('/support/articles?search=orders')
            ->assertOk()
            ->assertJsonPath('data.*.question', [$long, $light]);
    }

    public function test_the_path_of_an_uploaded_image_is_encoded_in_its_url(): void
    {
        config()->set('filesystems.disks.public.url', 'https://cdn.example.com/files');
        $this->article('chart', body: '![A](support-articles/my%20chart%20%281%29.png) ![B](support-articles/şema.png)');
        $this->signIn();

        $this->getJson('/support/articles/chart')
            ->assertOk()
            ->assertJsonPath(
                'data.body',
                '![A](https://cdn.example.com/files/support-articles/my%20chart%20%281%29.png) '
                    . '![B](https://cdn.example.com/files/support-articles/%C5%9Fema.png)',
            );
    }

    public function test_a_long_body_ends_at_a_line_break_so_no_image_or_link_is_halved(): void
    {
        $first = str_repeat('a', SupportArticleText::MARKDOWN_MAX_LENGTH - 30);
        $this->article('long', body: "{$first}\n\n![Chart](https://example.com/a-picture-with-a-long-name.png)");
        $this->signIn();

        $this->getJson('/support/articles/long')->assertOk()->assertJsonPath('data.body', "{$first}\n\n…");
    }

    public function test_an_uploaded_image_a_placeholder_names_is_an_absolute_url_too(): void
    {
        config()->set('filesystems.disks.public.url', 'https://cdn.example.com/files');
        $this->article('chart', body: '![Chart]([[chart]])');
        $this->app->instance(ResolvesSupportArticlePlaceholders::class, new class implements ResolvesSupportArticlePlaceholders
        {
            public function resolve(string $markdown, string $locale): string
            {
                return str_replace('[[chart]]', "support-articles/{$locale}.png", $markdown);
            }
        });
        $this->signIn();

        $this->getJson('/support/articles/chart')
            ->assertOk()
            ->assertJsonPath('data.body', '![Chart](https://cdn.example.com/files/support-articles/en.png)');
    }

    public function test_related_is_at_most_three_readable_articles_of_the_same_section(): void
    {
        foreach (range(1, 5) as $index) {
            $this->article("billing-{$index}", section: 'billing', sort: $index);
        }

        $this->article('hidden', section: 'billing', visibility: SupportArticleVisibility::AI_ONLY);
        $this->article('teams', section: 'teams');
        $this->signIn();

        $response = $this->getJson('/support/articles/billing-2')->assertOk();

        $this->assertSame(['billing-1', 'billing-3', 'billing-4'], $response->json('data.related.*.slug'));
        $this->assertSame(['id', 'slug', 'question'], array_keys($response->json('data.related.0')));
        $this->getJson('/support/articles/teams')->assertOk()->assertJsonPath('data.related', []);
    }

    public function test_a_section_carries_its_label_only_when_one_is_configured(): void
    {
        $this->article('cancel', section: 'billing');
        $this->article('eu', section: 'billing.eu');
        $this->article('team', section: 'teams');
        config()->set('magic-starter.support.articles.section_labels', [
            'billing' => [
                'en' => 'Billing',
                'tr' => 'Faturalar',
            ],
            'billing.eu' => 'VAT',
        ]);
        $this->signIn();

        $sections = $this->getJson(self::SECTIONS . '?locale=tr')->assertOk()->json('data');

        $this->assertSame(['billing', 'billing.eu', 'teams'], array_column($sections, 'section'));
        $this->assertSame('Faturalar', $sections[0]['section_label']);
        $this->assertSame('VAT', $sections[1]['section_label']);
        $this->assertArrayNotHasKey('section_label', $sections[2]);
        $this->getJson('/support/articles/cancel')->assertJsonPath('data.section_label', 'Billing');
        $this->getJson('/support/articles/team')->assertJsonMissingPath('data.section_label');

        // A config published before the key existed replaces the whole `support` block.
        config()->offsetUnset('magic-starter.support.articles.section_labels');
        $this->getJson(self::SECTIONS)->assertOk()->assertJsonMissingPath('data.0.section_label');
    }

    public function test_an_article_without_a_section_is_listed_under_null_and_relates_to_nothing(): void
    {
        $this->article('loose', section: '');
        $this->article('looser', section: '');
        $this->article('numbered', section: '7');
        $this->signIn();

        $this->getJson(self::SECTIONS)
            ->assertOk()
            ->assertJsonPath('data.*.section', [null, '7'])
            ->assertJsonPath('data.0.articles.*.slug', ['loose', 'looser']);
        $this->getJson('/support/articles/loose')
            ->assertOk()
            ->assertJsonPath('data.section', null)
            ->assertJsonPath('data.related', []);
    }

    public function test_the_answers_are_bounded(): void
    {
        $this->bulk(SupportArticleBrowser::MAX_ARTICLES + 5, static fn (int $index): string => 'busy');
        $this->bulk(SupportArticleBrowser::MAX_SECTIONS + 5, static fn (int $index): string => sprintf('s%03d', $index));
        $this->article('long', section: 'a', body: str_repeat('ş', SupportArticleText::MARKDOWN_MAX_LENGTH + 10));
        $this->signIn();

        $response = $this->getJson(self::SECTIONS)->assertOk()->assertJsonCount(SupportArticleBrowser::MAX_SECTIONS, 'data');

        $this->assertSame(['a', 'busy'], array_slice($response->json('data.*.section'), 0, 2));
        $this->assertCount(SupportArticleBrowser::MAX_ARTICLES, $response->json('data.1.articles'));
        $this->assertSame(SupportArticleBrowser::MAX_ARTICLES + 5, $response->json('data.1.articles_count'));

        $body = $this->getJson('/support/articles/long')->assertOk()->json('data.body');

        $this->assertSame(SupportArticleText::MARKDOWN_MAX_LENGTH, mb_strlen($body));
        $this->assertStringEndsWith('ş…', $body);
    }

    public function test_a_cold_read_is_one_query_per_locale_and_a_warm_one_none(): void
    {
        $this->bulk(20, static fn (int $index): string => "section-{$index}");
        $this->signIn();
        $queries = 0;
        DB::listen(static function ($query) use (&$queries): void {
            $queries += str_contains($query->sql, 'support_articles') ? 1 : 0;
        });

        $this->getJson(self::SECTIONS . '?locale=tr')->assertOk()->assertJsonCount(20, 'data');
        $this->assertSame(2, $queries, 'the requested and the default locale, whatever the number of articles');

        $this->getJson(self::SECTIONS . '?locale=tr')->assertOk();
        $this->getJson('/support/articles/section-1-1?locale=tr')->assertOk();
        $this->assertSame(2, $queries, 'the later reads came from the cached corpus');
    }

    public function test_browsing_rides_its_own_limiter_bucket(): void
    {
        $user = $this->user();
        $limiter = RateLimiter::limiter('magic-starter-support');
        $limitFor = static function (string $path) use ($limiter, $user): mixed {
            $request = Request::create($path);
            $request->setUserResolver(static fn (): ConcreteUser => $user);

            return $limiter($request);
        };
        $key = 'browse|' . $user->getAuthIdentifier();

        $this->assertSame($key, $limitFor('/api/v1/support/article-sections?locale=tr')->key);
        $this->assertSame($key, $limitFor('/api/v1/support/articles/cancel')->key);
        $this->assertSame($key, $limitFor('/api/v1/support/articles/attachments')->key);
        $this->assertSame(60, $limitFor('/api/v1/support/articles/cancel')->maxAttempts);
        $this->assertSame('articles|' . $user->getAuthIdentifier(), $limitFor('/api/v1/support/articles')->key);
        $this->assertSame('read|' . $user->getAuthIdentifier(), $limitFor('/api/v1/support/conversations')->key);

        // The host's route prefix is not part of what a request does.
        $this->assertSame(
            'read|' . $user->getAuthIdentifier(),
            $limitFor('/support/articles/v1/support/conversations')->key,
        );
        $this->assertSame($key, $limitFor('/x/attachments/y/support/articles/cancel')->key);
    }

    public function test_the_body_limit_holds_after_an_image_url_grew(): void
    {
        $image = '![Chart](support-articles/chart.png)';
        $this->article('long', body: $image . str_repeat('a', SupportArticleText::MARKDOWN_MAX_LENGTH - mb_strlen($image)));
        config()->set('filesystems.disks.public.url', 'https://cdn.example.com/files');
        $this->signIn();

        $body = $this->getJson('/support/articles/long')->assertOk()->json('data.body');

        $this->assertStringStartsWith('![Chart](https://cdn.example.com/files/support-articles/chart.png)', $body);
        $this->assertSame(SupportArticleText::MARKDOWN_MAX_LENGTH, mb_strlen($body));
        $this->assertStringEndsWith('…', $body);
    }

    public function test_the_sixty_first_read_of_a_minute_is_refused_and_the_suggestions_still_answer(): void
    {
        $this->article('cancel');
        $this->signIn();

        foreach (range(1, 60) as $ignored) {
            $this->getJson('/support/articles/cancel')->assertOk();
        }

        $this->getJson(self::SECTIONS)->assertTooManyRequests();
        $this->getJson('/support/articles?search=cancel')->assertOk();
    }

    #[DataProvider('keyModes')]
    public function test_the_id_is_the_key_of_the_deployment(bool $useUuids): void
    {
        $this->signIn();
        Schema::drop('support_articles');
        config()->set('magic-starter.use_uuids', $useUuids);
        $this->migrateArticles();
        $article = $this->article('cancel');
        $this->article('refund');

        $this->assertSame($useUuids, is_string($article->getKey()));
        $this->assertSame(
            $article->getKey(),
            $this->getJson('/support/articles/cancel')->assertOk()->json('data.id'),
        );
        $this->assertContains(
            $article->getKey(),
            $this->getJson(self::SECTIONS)->assertOk()->json('data.0.articles.*.id'),
        );
        $this->getJson('/support/articles/' . $article->getKey())->assertNotFound();
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function keyModes(): array
    {
        return [
            'uuid' => [true],
            'integer' => [false],
        ];
    }

    private function migrateArticles(): void
    {
        (require __DIR__ . '/../../../database/migrations/create_support_articles_table.php')->up();
    }

    private function user(): ConcreteUser
    {
        return ConcreteUser::create([
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => 'secret',
        ]);
    }

    private function signIn(): void
    {
        $this->actingAs($this->user(), 'sanctum');
    }

    /**
     * The attributes of an article whose Turkish text is in the given state.
     *
     * @return array<string, array<string, string>>
     */
    private function turkish(string $state): array
    {
        return [
            'question' => [
                'en' => 'What is it?',
                'tr' => 'Nedir?',
            ],
            'body' => [
                'en' => 'Text.',
                'tr' => 'Metin.',
            ],
            'locale_state' => [
                'en' => SupportArticle::LOCALE_APPROVED,
                'tr' => $state,
            ],
        ];
    }

    /**
     * Many live English articles; the slug is the section and the index.
     *
     * @param  callable(int): string  $section
     */
    private function bulk(int $count, callable $section): void
    {
        foreach (range(1, $count) as $index) {
            $this->article("{$section($index)}-{$index}", section: $section($index), sort: $index);
        }
    }

    /**
     * A live, approved, public English article unless told otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function article(
        string $slug,
        string $section = 'general',
        int $sort = 0,
        SupportArticleVisibility $visibility = SupportArticleVisibility::PUBLIC,
        string $body = 'Everything about it.',
        array $attributes = [],
    ): SupportArticle {
        return SupportArticle::factory()->create([
            'slug' => $slug,
            'section' => $section,
            'sort' => $sort,
            'visibility' => $visibility,
            'question' => ['en' => "About {$slug}?"],
            'body' => ['en' => $body],
            ...$attributes,
        ]);
    }
}
