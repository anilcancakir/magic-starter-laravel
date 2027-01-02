<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

use AnilcanCakir\MagicStarter\Contracts\RecordsAiRuns;
use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Filament\Resources\AiRuns\Pages\ViewAiRun;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunOutcome;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunPicture;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunStart;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use AnilcanCakir\MagicStarter\Tests\Fixtures\Filament\ClosedAiRunResource;
use AnilcanCakir\MagicStarter\Tests\Fixtures\Filament\HidingAiRunResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;

/**
 * The pictures of a run on its panel page, and the one route that serves them.
 */
class AiRunPictureResourceTest extends FilamentTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [
            Features::aiRuns(),
        ]);
        $app['config']->set('magic-starter.ai_runs.pictures.disk', 'ai-pictures');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('ai-pictures');
    }

    public function test_the_page_shows_input_and_output_pictures_apart_and_above_the_bodies(): void
    {
        $run = $this->run_();

        [$input, $output] = AiRun::query()->findOrFail($run)->storedPictures();

        Livewire::actingAs($this->staff())
            ->test(ViewAiRun::class, ['record' => $run])
            ->assertSeeInOrder(['Pictures', 'Input', $this->url($run, $input['id']), 'Front photo', 'Output'])
            ->assertSeeInOrder([$this->url($run, $output['id']), 'Bodies']);
    }

    public function test_a_run_without_pictures_and_an_application_without_the_column_show_no_section(): void
    {
        $run = $this->app->make(RecordsAiRuns::class)->start(new AiRunStart(feature: 'meal.scan', input: 'Hi'));

        Livewire::actingAs($this->staff())
            ->test(ViewAiRun::class, ['record' => $run])
            ->assertDontSee('Pictures')
            ->assertSee('Bodies');

        (require __DIR__ . '/../../database/migrations/add_pictures_to_ai_runs_table.php')->down();

        Livewire::actingAs($this->staff())
            ->test(ViewAiRun::class, ['record' => $run])
            ->assertDontSee('Pictures')
            ->assertSee('Bodies');
    }

    public function test_staff_are_served_the_picture_with_fixed_headers(): void
    {
        $run = $this->run_();
        $staff = $this->staff();

        foreach (AiRun::query()->findOrFail($run)->storedPictures() as $picture) {
            $served = $this->actingAs($staff)->get($this->url($run, $picture['id']));

            $served->assertOk()
                ->assertHeader('Content-Type', 'image/png')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('private', (string) $served->headers->get('Cache-Control'));
            $this->assertStringContainsString('no-store', (string) $served->headers->get('Cache-Control'));
            $this->assertSame(Storage::disk('ai-pictures')->get($picture['path']), $served->streamedContent());
        }
    }

    public function test_the_disk_of_the_entry_serves_after_the_setting_was_turned_off(): void
    {
        $run = $this->run_();
        $picture = AiRun::query()->findOrFail($run)->storedPictures()[0];
        config()->set('magic-starter.ai_runs.pictures.disk', null);

        $this->actingAs($this->staff())->get($this->url($run, $picture['id']))->assertOk();
    }

    public function test_a_user_the_panel_refuses_gets_nothing(): void
    {
        $run = $this->run_();
        $picture = AiRun::query()->findOrFail($run)->storedPictures()[0];

        $this->actingAs($this->user('someone@example.com'))
            ->get($this->url($run, $picture['id']))
            ->assertForbidden();
    }

    public function test_a_signed_out_visitor_is_sent_to_the_login(): void
    {
        $run = $this->run_();
        $picture = AiRun::query()->findOrFail($run)->storedPictures()[0];

        $this->get($this->url($run, $picture['id']))->assertRedirect();
    }

    public function test_staff_the_resource_does_not_let_view_the_run_are_refused(): void
    {
        $run = $this->run_();
        $picture = AiRun::query()->findOrFail($run)->storedPictures()[0];
        $staff = $this->staff();
        MagicStarterPlugin::get()->resource('ai_runs', HidingAiRunResource::class);

        $this->actingAs($staff)->get($this->url($run, $picture['id']))->assertForbidden();
    }

    public function test_staff_the_resource_keeps_out_altogether_are_refused(): void
    {
        $run = $this->run_();
        $picture = AiRun::query()->findOrFail($run)->storedPictures()[0];
        $staff = $this->staff();
        MagicStarterPlugin::get()->resource('ai_runs', ClosedAiRunResource::class);

        $this->actingAs($staff)->get($this->url($run, $picture['id']))->assertForbidden();
    }

    public function test_a_picture_on_a_disk_that_is_no_longer_configured_is_not_found(): void
    {
        Exceptions::fake();
        $run = $this->run_();
        $record = AiRun::query()->findOrFail($run);
        $record->pictures = [['disk' => 'removed-disk'] + $record->storedPictures()[0]];
        $record->save();

        $this->actingAs($this->staff())
            ->get($this->url($run, $record->storedPictures()[0]['id']))
            ->assertNotFound();
        Exceptions::assertReported(InvalidArgumentException::class);
    }

    public function test_the_page_shows_no_section_while_the_plugin_mounts_no_run_log(): void
    {
        $run = $this->run_();
        MagicStarterPlugin::get()->withoutResources(['ai_runs']);

        Livewire::actingAs($this->staff())
            ->test(ViewAiRun::class, ['record' => $run])
            ->assertDontSee('Pictures')
            ->assertSee('Bodies');
    }

    public function test_a_picture_that_is_gone_or_belongs_to_another_run_is_not_found(): void
    {
        $run = $this->run_();
        $other = $this->run_();
        $picture = AiRun::query()->findOrFail($run)->storedPictures()[0];
        $staff = $this->staff();

        $this->actingAs($staff)->get($this->url($other, $picture['id']))->assertNotFound();
        $this->actingAs($staff)->get($this->url($run, 'no-such-picture'))->assertNotFound();
        $this->actingAs($staff)->get($this->url('no-such-run', $picture['id']))->assertNotFound();

        Storage::disk('ai-pictures')->delete($picture['path']);

        $this->actingAs($staff)->get($this->url($run, $picture['id']))->assertNotFound();
    }

    /**
     * A finished run with one labelled input picture and one output picture.
     */
    private function run_(): int|string
    {
        $recorder = $this->app->make(RecordsAiRuns::class);
        ob_start();
        imagepng(imagecreatetruecolor(2, 2));
        $bytes = (string) ob_get_clean();

        $run = $recorder->start(new AiRunStart(feature: 'meal.scan', input: 'What is this?', pictures: [
            new AiRunPicture($bytes, 'image/png', label: 'Front photo'),
        ]));
        $recorder->finish($run, new AiRunOutcome(AiRunStatus::SUCCEEDED, output: 'A pear.', pictures: [
            new AiRunPicture($bytes, 'image/png'),
        ]));

        $this->assertNotNull($run);

        return $run;
    }

    private function url(int|string $run, string $picture): string
    {
        return url("/admin/magic-starter/ai-run-pictures/{$run}/{$picture}");
    }

    private function staff(): ConcreteAdminUser
    {
        config()->set('magic-starter.admin.emails', ['staff@example.com']);

        return $this->user('staff@example.com');
    }

    private function user(string $email): ConcreteAdminUser
    {
        return ConcreteAdminUser::query()->firstOrCreate(['email' => $email], [
            'name' => 'Staff',
            'password' => 'secret',
            'email_verified_at' => Carbon::now(),
        ]);
    }
}
