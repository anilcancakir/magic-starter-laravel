<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

use AnilcanCakir\MagicStarter\Contracts\DeletesAiPromptOverrides;
use AnilcanCakir\MagicStarter\Contracts\PreviewsPrompts;
use AnilcanCakir\MagicStarter\Contracts\SavesAiPromptOverrides;
use AnilcanCakir\MagicStarter\Events\AdminActionPerformed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\AiPromptOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Pages\CreateAiPromptOverride;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Pages\EditAiPromptOverride;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\RelationManagers\VersionsRelationManager;
use AnilcanCakir\MagicStarter\Filament\Resources\AiRuns\AiRunResource;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Models\AiPromptOverrideVersion;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptPreview;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptPreviewer;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptPreviewFailed;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptPreviewRefused;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptRegistry;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use Closure;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use SensitiveParameterValue;

/**
 * The two judgement aids of the prompt workbench: the versions of a key with their diff and
 * restore, and the preview of an unsaved body through the binding the host supplies.
 */
class AiPromptWorkbenchTest extends FilamentTestCase
{
    private const KEY = 'incident.analysis';

    private string $default = 'Analyse the incident carefully.';

    /** @var list<string> */
    private array $phrases = ['incident'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [Features::aiPrompts(), Features::aiRuns()]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->define($this->phrases);
    }

    public function test_the_edit_page_lists_only_the_versions_of_its_key(): void
    {
        $override = $this->save('First incident wording.');
        $this->save('Second incident wording.');
        $other = AiPromptOverrideVersion::query()->create([
            'key' => 'status.summary',
            'body' => 'Other.',
            'default_hash' => str_repeat('a', 64),
        ]);

        $this->versions($override)
            ->assertCanSeeTableRecords($override->versions, inOrder: true)
            ->assertCanNotSeeTableRecords([$other])
            ->assertSee('staff@example.com');
    }

    public function test_the_restore_modal_shows_an_escaped_diff_against_the_current_body(): void
    {
        $this->save('First <b>incident</b> wording.');
        $override = $this->save('Second incident wording.');

        $this->versions($override)
            ->mountTableAction('restore', $this->version('First <b>incident</b> wording.'))
            ->assertMountedActionModalSee('-Second incident wording.')
            ->assertMountedActionModalSeeHtml('+First &lt;b&gt;incident&lt;/b&gt; wording.')
            ->assertMountedActionModalDontSeeHtml('<b>incident</b>');
    }

    public function test_restoring_saves_the_version_as_a_new_one(): void
    {
        Event::fake([AdminActionPerformed::class]);

        $this->save('First incident wording.');
        $override = $this->save('Second incident wording.');
        $first = $this->version('First incident wording.');

        $this->versions($override)
            ->callTableAction('restore', $first)
            ->assertHasNoTableActionErrors()
            ->assertRedirect(AiPromptOverrideResource::getUrl('edit', ['record' => $override]));

        $this->assertSame('First incident wording.', $override->refresh()->body);

        $versions = $override->versions;
        $this->assertCount(3, $versions);
        $this->assertSame($first->body, $versions[0]->body);
        $this->assertSame($first->default_hash, $versions[0]->default_hash);
        $this->assertFalse($versions[0]->is($first));

        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'ai_prompt.restored'
                && $event->context === ['version' => $first->getKey()],
        );
    }

    public function test_the_version_in_use_offers_no_restore(): void
    {
        $this->save('First incident wording.');
        $override = $this->save('Second incident wording.');

        $this->versions($override)
            ->assertTableActionHidden('restore', $this->version('Second incident wording.'))
            ->assertTableActionVisible('restore', $this->version('First incident wording.'));
    }

    public function test_a_removal_is_listed_with_who_made_it_and_offers_no_restore(): void
    {
        $override = $this->save('First incident wording.');
        $remover = $this->user('remover@example.com');
        app(DeletesAiPromptOverrides::class)->delete($remover, $override);
        $removal = AiPromptOverrideVersion::newestFor(self::KEY);

        // Until the prompt has an override again, the create page says who took the last one away.
        Livewire::actingAs($this->staff())->test(CreateAiPromptOverride::class)
            ->assertDontSee('remover@example.com')
            ->set('data.key', self::KEY)
            ->assertSee('remover@example.com');

        $override = $this->save('Second incident wording.');
        $this->versions($override)
            ->assertCanSeeTableRecords([$removal])
            ->assertTableColumnStateSet('change', 'Removed', $removal)
            ->assertTableColumnStateSet('change', 'Saved', $override->recordedVersion)
            ->assertSee('remover@example.com')
            ->assertTableActionHidden('restore', $removal);

        app(DeletesAiPromptOverrides::class)->delete($remover, $override);
        AiPromptOverrideVersion::query()->update(['saved_by' => null]);
        Livewire::actingAs($this->staff())->test(CreateAiPromptOverride::class)
            ->set('data.key', self::KEY)
            ->assertSee(__('magic-starter::admin_ai.prompts.versions.unknown_author'));
    }

    public function test_an_edit_page_open_since_before_a_removal_is_not_found_and_saves_nothing(): void
    {
        $override = $this->save('First incident wording.');
        $first = $this->version('First incident wording.');
        Livewire::withoutLazyLoading();
        $page = (string) $this->actingAs($this->staff())
            ->get(AiPromptOverrideResource::getUrl('edit', ['record' => $override]))
            ->assertOk()
            ->getContent();
        $editor = $this->snapshotOf($page, EditAiPromptOverride::class);
        $list = $this->snapshotOf($page, VersionsRelationManager::class);
        app(DeletesAiPromptOverrides::class)->delete($this->staff(), $override);

        $this->callComponent($editor, [['save', []]], ['data.body' => 'Second incident wording.'])->assertNotFound();
        $this->callComponent($list, [
            ['mountTableAction', ['restore', (string) $first->getKey()]],
            ['callMountedTableAction', []],
        ])->assertNotFound();

        $this->assertSame(0, AiPromptOverride::query()->count());
    }

    public function test_a_prompt_nobody_removed_an_override_of_shows_no_removal(): void
    {
        Livewire::actingAs($this->staff())->test(CreateAiPromptOverride::class)
            ->set('data.key', self::KEY)
            ->assertDontSee(__('magic-starter::admin_ai.prompts.fields.last_removal'));
    }

    public function test_a_version_missing_a_phrase_required_since_is_refused_with_the_reason(): void
    {
        $this->save('First incident wording.');
        $override = $this->save('Second incident wording. VERDICT:');

        $this->app->forgetInstance(PromptRegistry::class);
        $this->define(['VERDICT:'], 'Analyse the incident. VERDICT:');

        $this->versions($override)
            ->callTableAction('restore', $this->version('First incident wording.'), data: ['reviewed' => true]);

        FilamentNotification::assertNotified(FilamentNotification::make()->danger()->title(
            (string) __('magic-starter::admin_ai.refusals.missing_phrases', ['phrases' => '[VERDICT:]']),
        ));
        $this->assertSame('Second incident wording. VERDICT:', $override->refresh()->body);
        $this->assertSame(2, AiPromptOverrideVersion::query()->count());
    }

    public function test_a_version_written_against_an_older_default_asks_for_the_review_tick(): void
    {
        $this->save('First incident wording.');
        $override = $this->save('Second incident wording.');
        $first = $this->version('First incident wording.');
        $this->default = 'Analyse the incident, newer wording.';

        $this->versions($override)
            ->callTableAction('restore', $first)
            ->assertHasTableActionErrors(['reviewed']);
        $this->assertSame('Second incident wording.', $override->refresh()->body);

        $this->versions($override)
            ->callTableAction('restore', $first, data: ['reviewed' => true])
            ->assertHasNoTableActionErrors();
        $this->assertSame('First incident wording.', $override->refresh()->body);
        $this->assertSame(hash('sha256', $this->default), $override->default_hash);
    }

    public function test_without_the_versions_table_the_list_is_hidden_and_the_page_still_saves(): void
    {
        $override = $this->save('First incident wording.');
        $this->assertTrue(VersionsRelationManager::canViewForRecord($override, EditAiPromptOverride::class));

        Schema::drop('ai_prompt_override_versions');
        $this->assertFalse(VersionsRelationManager::canViewForRecord($override, EditAiPromptOverride::class));

        $this->edit($override)
            ->assertDontSeeLivewire(VersionsRelationManager::class)
            ->fillForm(['body' => 'Second incident wording.'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertDispatched(VersionsRelationManager::OVERRIDE_SAVED);

        $this->assertSame('Second incident wording.', $override->refresh()->body);
    }

    public function test_without_a_binding_the_preview_action_does_not_exist(): void
    {
        $override = $this->save('First incident wording.');

        $this->edit($override)->assertActionDoesNotExist('preview');
        Livewire::actingAs($this->staff())->test(CreateAiPromptOverride::class)
            ->set('data.key', self::KEY)
            ->assertActionDoesNotExist('preview');
    }

    public function test_the_edit_page_previews_the_unsaved_body_and_shows_the_answer_escaped(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $host = $this->bindHost('<b>All</b> good.');
        $override = $this->save('First incident wording.');

        $page = $this->edit($override)
            ->fillForm(['body' => 'Unsaved incident wording.'])
            ->callAction('preview', ['sample_input' => 'The api is down.']);

        $page->assertMountedActionModalSeeHtml('&lt;b&gt;All&lt;/b&gt; good.')
            ->assertMountedActionModalDontSeeHtml('<b>All</b>')
            ->assertMountedActionModalSee((string) AiRun::query()->sole()->getKey());

        $this->assertSame([
            [self::KEY, "Unsaved incident wording.\n\nBoundary.", 'The api is down.'],
        ], $host->calls);
        $this->assertSame('First incident wording.', $override->refresh()->body);

        // What staff typed goes to the run log alone, never into the audit trail.
        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'ai_prompt.previewed'
                && $event->context === ['key' => self::KEY],
        );
    }

    public function test_the_create_page_previews_the_chosen_prompt(): void
    {
        $host = $this->bindHost('Fine.');

        Livewire::actingAs($this->staff())->test(CreateAiPromptOverride::class)
            ->assertActionHidden('preview')
            ->set('data.key', self::KEY)
            ->fillForm(['body' => 'A new incident wording.'])
            ->callAction('preview', ['sample_input' => 'The api is down.'])
            ->assertMountedActionModalSee('Fine.');

        $this->assertSame("A new incident wording.\n\nBoundary.", $host->calls[0][1]);
        $this->assertSame(0, AiPromptOverride::query()->count());
    }

    public function test_an_example_fills_the_sample_input_and_the_result_links_to_the_run(): void
    {
        $this->defineWithSamples([
            'An outage' => static fn (): string => 'The api is down.',
            'Too long' => static fn (): string => str_repeat('a', PromptPreviewer::MAX_SAMPLE_LENGTH + 1),
        ]);
        $host = $this->bindHost('Fine.');

        $page = Livewire::actingAs($this->staff())->test(CreateAiPromptOverride::class)
            ->set('data.key', 'sampled')
            ->mountAction('preview')
            ->set('mountedActions.0.data.example', 'An outage')
            ->assertActionDataSet(['sample_input' => 'The api is down.'])
            ->set('mountedActions.0.data.example', 'Too long')
            ->assertActionDataSet(['sample_input' => 'The api is down.'])
            // Clearing the choice keeps what is typed.
            ->set('mountedActions.0.data.example', null)
            ->assertActionDataSet(['sample_input' => 'The api is down.']);

        FilamentNotification::assertNotified((string) __('magic-starter::admin_ai.refusals.sample_too_long', [
            'max' => (string) PromptPreviewer::MAX_SAMPLE_LENGTH,
        ]));

        $page->callMountedAction()->assertMountedActionModalSeeHtml(
            AiRunResource::getUrl('view', ['record' => AiRun::query()->sole()]),
        );
        $this->assertSame('The api is down.', $host->calls[0][2]);
    }

    public function test_a_body_missing_a_required_phrase_is_not_previewed(): void
    {
        $host = $this->bindHost('Fine.');

        $this->edit($this->save('First incident wording.'))
            ->fillForm(['body' => 'Something else.'])
            ->callAction('preview', ['sample_input' => 'The api is down.']);

        FilamentNotification::assertNotified(FilamentNotification::make()->danger()->title(
            (string) __('magic-starter::admin_ai.refusals.missing_phrases', ['phrases' => '[incident]']),
        ));
        $this->assertSame([], $host->calls);
    }

    public function test_the_sample_input_field_carries_the_length_limit(): void
    {
        $host = $this->bindHost('Fine.');

        $this->edit($this->save('First incident wording.'))
            ->callAction('preview', ['sample_input' => str_repeat('a', PromptPreviewer::MAX_SAMPLE_LENGTH + 1)])
            ->assertHasActionErrors(['sample_input' => 'max']);

        $this->assertSame([], $host->calls);
    }

    public function test_a_throwing_preview_shows_a_neutral_failure(): void
    {
        Exceptions::fake();
        $this->bindHost(new RuntimeException('Provider said: key sk-secret is invalid.'));

        $this->edit($this->save('First incident wording.'))
            ->callAction('preview', ['sample_input' => 'The api is down.'])
            ->assertMountedActionModalDontSee('sk-secret')
            ->assertDontSee('sk-secret');

        FilamentNotification::assertNotified(FilamentNotification::make()->danger()->title(
            (string) __('magic-starter::admin_ai.refusals.preview_failed'),
        ));
        Exceptions::assertReported(PromptPreviewFailed::class);
        Exceptions::assertNotReported(RuntimeException::class);
    }

    public function test_a_refused_preview_shows_the_hosts_message(): void
    {
        Exceptions::fake();
        $this->bindHost(new PromptPreviewRefused('No AI key is configured.'));

        $this->edit($this->save('First incident wording.'))
            ->callAction('preview', ['sample_input' => 'The api is down.']);

        FilamentNotification::assertNotified(
            FilamentNotification::make()->danger()->title('No AI key is configured.'),
        );
        Exceptions::assertNothingReported();
        $this->assertSame(0, AiRun::query()->count());
    }

    public function test_a_reported_preview_hides_the_sample_from_the_arguments_of_its_frames(): void
    {
        Exceptions::fake();
        $this->bindHost(new RuntimeException('Down.'));
        $page = $this->edit($this->save('First incident wording.'));

        $ignored = (string) ini_set('zend.exception_ignore_args', '0');

        try {
            $page->callAction('preview', ['sample_input' => 'The api is down.']);
        } finally {
            ini_set('zend.exception_ignore_args', $ignored);
        }

        Exceptions::assertReported(function (PromptPreviewFailed $report): bool {
            $frame = Arr::first(
                $report->getTrace(),
                static fn (array $frame): bool => $frame['function'] === 'previewBody',
            );

            $this->assertInstanceOf(SensitiveParameterValue::class, $frame['args'][1]);

            return true;
        });
    }

    public function test_the_edit_page_refuses_a_save_over_a_version_it_did_not_open_on(): void
    {
        $override = $this->save('First incident wording.');

        $page = $this->edit($override)
            ->fillForm(['body' => 'Second incident wording.'])
            ->call('save')
            ->assertHasNoFormErrors()
            // The page keeps up with its own saves.
            ->fillForm(['body' => 'Third incident wording.'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Third incident wording.', $override->refresh()->body);

        $this->save('Rival incident wording.');
        $page->fillForm(['body' => 'Fourth incident wording.'])->call('save');

        $this->assertChangedSinceLoaded();
        $this->assertSame('Rival incident wording.', $override->refresh()->body);
    }

    public function test_the_edit_page_opens_on_the_body_of_the_version_it_loaded(): void
    {
        $override = $this->save('First incident wording.');
        $this->rivalAfter('/^select \* from .ai_prompt_overrides. /', fn () => $this->save('Rival incident wording.'));

        $page = $this->edit($override);

        $loaded = AiPromptOverrideVersion::query()->findOrFail($page->get('data.loaded_version'));
        $this->assertSame('Rival incident wording.', $loaded->body);
        $this->assertSame($loaded->body, $page->get('data.body'));
    }

    public function test_a_save_right_after_the_pages_own_is_not_taken_for_it(): void
    {
        $override = $this->save('First incident wording.');
        $page = $this->edit($override)->fillForm(['body' => 'Second incident wording.']);

        $this->rivalAfter(
            '/^insert into .ai_prompt_override_versions. /',
            fn () => $this->save('Rival incident wording.'),
        );
        $page->call('save')->assertHasNoFormErrors();
        $page->fillForm(['body' => 'Third incident wording.'])->call('save');

        $this->assertChangedSinceLoaded();
        $this->assertSame('Rival incident wording.', $override->refresh()->body);
    }

    public function test_a_rival_save_of_the_same_body_is_not_taken_for_the_pages_own(): void
    {
        $override = $this->save('First incident wording.');
        $page = $this->edit($override)->fillForm(['body' => 'Second incident wording.']);

        $this->rivalAfter(
            '/^insert into .ai_prompt_override_versions. /',
            fn () => $this->save('Second incident wording.'),
        );
        $page->call('save')->assertHasNoFormErrors();
        $page->fillForm(['body' => 'Third incident wording.'])->call('save');

        $this->assertChangedSinceLoaded();
        $this->assertSame('Second incident wording.', $override->refresh()->body);
    }

    public function test_the_preview_modal_says_that_the_run_log_keeps_the_text(): void
    {
        $this->bindHost('Fine.');
        $page = $this->edit($this->save('First incident wording.'));

        $page->mountAction('preview')->assertMountedActionModalSee('the AI run log keeps the prompt');
        $this->assertStringContainsString(
            'AI çalıştırma günlüğü',
            (string) __('magic-starter::admin_ai.prompts.actions.preview.description', locale: 'tr'),
        );
    }

    public function test_the_restore_modal_draws_its_diff_from_the_version_it_loaded(): void
    {
        $this->save('First incident wording.');
        $override = $this->save('Second incident wording.');
        $versions = $this->versions($override);
        $first = $this->version('First incident wording.');

        $this->rivalAfter(
            '/^select \* from .ai_prompt_overrides. /',
            fn () => $this->save('Rival incident wording.'),
        );

        $versions->mountTableAction('restore', $first)
            ->assertMountedActionModalSee('-Rival incident wording.')
            ->assertMountedActionModalDontSee('Second incident wording.');
    }

    public function test_a_restore_is_refused_when_the_body_changed_after_the_diff_was_shown(): void
    {
        $this->save('First incident wording.');
        $override = $this->save('Second incident wording.');

        $versions = $this->versions($override)
            ->mountTableAction('restore', $this->version('First incident wording.'));
        $this->save('Rival incident wording.');
        $versions->callMountedTableAction();

        $this->assertChangedSinceLoaded();
        $this->assertSame('Rival incident wording.', $override->refresh()->body);
    }

    public function test_the_create_page_opens_on_the_newest_version_of_a_deleted_override(): void
    {
        $override = $this->save('First incident wording.');
        app(DeletesAiPromptOverrides::class)->delete($this->staff(), $override);

        $create = fn (): Testable => Livewire::actingAs($this->staff())->test(CreateAiPromptOverride::class)
            ->set('data.key', self::KEY)
            ->fillForm(['body' => 'New incident wording.']);

        $stale = $create();
        $create()->call('create')->assertHasNoFormErrors();
        $override = AiPromptOverride::query()->sole();
        app(DeletesAiPromptOverrides::class)->delete($this->staff(), $override);

        $stale->call('create');

        $this->assertChangedSinceLoaded();
        $this->assertSame(0, AiPromptOverride::query()->count());
    }

    public function test_a_user_outside_the_panel_gate_can_list_restore_and_preview_nothing(): void
    {
        $host = $this->bindHost('Fine.');
        $this->save('First incident wording.');
        $override = $this->save('Second incident wording.');
        $first = $this->version('First incident wording.');
        $url = AiPromptOverrideResource::getUrl('edit', ['record' => $override]);

        // What a staff member's open page holds, replayed below by somebody else.
        Livewire::withoutLazyLoading();
        $page = (string) $this->actingAs($this->staff())->get($url)->assertOk()->getContent();
        $editor = $this->snapshotOf($page, EditAiPromptOverride::class);
        $list = $this->snapshotOf($page, VersionsRelationManager::class);
        $restore = [['mountTableAction', ['restore', (string) $first->getKey()]], ['callMountedTableAction', []]];
        $editor = $this->callComponent($editor, [['mountAction', ['preview']]])
            ->assertOk()
            ->json('components.0.snapshot');
        $preview = [['callMountedAction', []]];
        $sample = ['mountedActions.0.data.sample_input' => 'The api is down.'];

        $this->actingAs($this->user('member@example.com'));

        $this->get($url)->assertForbidden();
        $this->callComponent($list, [])->assertForbidden();
        $this->callComponent($list, $restore)->assertForbidden();
        $this->callComponent($editor, $preview, $sample)->assertForbidden();
        $this->assertSame('Second incident wording.', $override->refresh()->body);
        $this->assertSame([], $host->calls);

        // The control: the same requests are good ones when staff send them.
        $this->actingAs($this->staff());
        $this->callComponent($list, [])->assertOk()->assertSee('First incident wording.');
        $this->callComponent($editor, $preview, $sample)->assertOk();
        $this->assertCount(1, $host->calls);
        $this->callComponent($list, $restore)->assertOk();
        $this->assertSame('First incident wording.', $override->refresh()->body);
    }

    /**
     * The state a page sent to the browser for one of its components.
     */
    private function snapshotOf(string $html, string $component): string
    {
        $name = Livewire::new($component)->getName();

        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);

            if (json_decode($snapshot, true)['memo']['name'] === $name) {
                return $snapshot;
            }
        }

        $this->fail("The page holds no [{$name}].");
    }

    /**
     * What the browser sends when somebody presses a button of the component; no call is a refresh.
     *
     * @param  list<array{string, list<mixed>}>  $calls
     * @param  array<string, mixed>  $updates  What they typed first.
     */
    private function callComponent(string $snapshot, array $calls, array $updates = []): TestResponse
    {
        // A process of its own per request: Livewire skips the panel's gate for a second component of one page.
        Livewire::flushState();

        return $this->withHeaders(['X-Livewire' => 'true'])->postJson(Livewire::getUpdateUri(), [
            'components' => [
                [
                    'snapshot' => $snapshot,
                    'updates' => $updates,
                    'calls' => array_map(static fn (array $call): array => [
                        'path' => '',
                        'method' => $call[0],
                        'params' => $call[1],
                    ], $calls),
                ],
            ],
        ]);
    }

    /**
     * Runs the rival once, right after the first query that matches.
     *
     * @param  Closure(): mixed  $rival
     */
    private function rivalAfter(string $pattern, Closure $rival): void
    {
        $ran = false;

        DB::listen(static function (QueryExecuted $query) use ($pattern, $rival, &$ran): void {
            if ($ran || ! preg_match($pattern, $query->sql)) {
                return;
            }

            $ran = true;
            $rival();
        });
    }

    private function assertChangedSinceLoaded(): void
    {
        FilamentNotification::assertNotified(FilamentNotification::make()->danger()->title(
            (string) __('magic-starter::admin_ai.refusals.changed_since_loaded'),
        ));
    }

    /**
     * @param  list<string>  $phrases
     */
    private function define(array $phrases, ?string $default = null): void
    {
        $this->default = $default ?? $this->default;

        app(PromptRegistry::class)->define(
            self::KEY,
            'Incident analysis',
            fn (): string => $this->default,
            static fn (): string => 'Boundary.',
            $phrases,
        );
    }

    /**
     * @param  array<string, Closure(): string>  $samples
     */
    private function defineWithSamples(array $samples): void
    {
        app(PromptRegistry::class)->define(
            'sampled',
            'Sampled',
            static fn (): string => 'Sample me.',
            static fn (): string => 'Boundary.',
            samples: $samples,
        );
    }

    private function save(string $body): AiPromptOverride
    {
        return app(SavesAiPromptOverrides::class)->save($this->staff(), [
            'key' => self::KEY,
            'body' => $body,
            'loaded_default_hash' => hash('sha256', $this->default),
        ]);
    }

    private function version(string $body): AiPromptOverrideVersion
    {
        return AiPromptOverrideVersion::query()->where('body', $body)->firstOrFail();
    }

    private function versions(AiPromptOverride $override): Testable
    {
        return Livewire::actingAs($this->staff())->test(VersionsRelationManager::class, [
            'ownerRecord' => $override,
            'pageClass' => EditAiPromptOverride::class,
        ]);
    }

    private function edit(AiPromptOverride $override): Testable
    {
        return Livewire::actingAs($this->staff())->test(EditAiPromptOverride::class, [
            'record' => $override->getKey(),
        ]);
    }

    /**
     * Binds a host that answers the text, or throws the exception, and keeps what it was asked.
     *
     * @return PreviewsPrompts&object{calls: list<array{string, string, string}>}
     */
    private function bindHost(string|RuntimeException $answer): PreviewsPrompts
    {
        return $this->app->instance(PreviewsPrompts::class, new class($answer) implements PreviewsPrompts
        {
            /** @var list<array{string, string, string}> */
            public array $calls = [];

            public function __construct(
                private readonly string|RuntimeException $answer,
            ) {}

            public function preview(
                Authenticatable $staff,
                string $key,
                string $text,
                string $sampleInput,
            ): PromptPreview {
                $this->calls[] = [$key, $text, $sampleInput];

                return is_string($this->answer) ? new PromptPreview($this->answer) : throw $this->answer;
            }
        });
    }

    private function user(string $email): ConcreteAdminUser
    {
        return ConcreteAdminUser::query()->create([
            'name' => 'Member',
            'email' => $email,
            'password' => 'secret',
            'email_verified_at' => Carbon::now(),
        ]);
    }

    private function staff(): ConcreteAdminUser
    {
        config()->set('magic-starter.admin.emails', ['staff@example.com']);

        return ConcreteAdminUser::query()->firstOrCreate(['email' => 'staff@example.com'], [
            'name' => 'Staff',
            'password' => 'secret',
            'email_verified_at' => Carbon::now(),
        ]);
    }
}
