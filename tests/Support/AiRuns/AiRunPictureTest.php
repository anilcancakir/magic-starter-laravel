<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\AiRuns;

use AnilcanCakir\MagicStarter\Contracts\DiscardsAiRuns;
use AnilcanCakir\MagicStarter\Contracts\RecordsAiRuns;
use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunOutcome;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunPicture;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunRecorder;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunStart;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;

/**
 * The pictures of an AI run: which are kept, that their files never outlive a row that does not name them, and
 * that a failing disk never reaches the caller.
 *
 * No `RefreshDatabase`, so a host's `DB::transaction()` is the real outermost one, as in AiRunRecorderTest.
 */
class AiRunPictureTest extends TestCase
{
    private const DISK = 'ai-pictures';

    protected function setUp(): void
    {
        parent::setUp();

        (new ReflectionProperty(AiRunRecorder::class, 'warnedMissingTables'))->setValue(null, []);

        config([
            'magic-starter.features' => [Features::aiRuns()],
            'magic-starter.ai_runs.pictures.disk' => self::DISK,
        ]);

        Storage::fake(self::DISK);

        foreach (['create_ai_runs_table', 'create_ai_run_attempts_table', 'add_pictures_to_ai_runs_table'] as $file) {
            (require __DIR__ . "/../../../database/migrations/{$file}.php")->up();
        }
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_start_stores_the_input_pictures_under_the_run_and_describes_them_on_the_row(): void
    {
        Carbon::setTestNow('2027-01-01 10:00:00');
        $bytes = self::image('png');

        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [
            new AiRunPicture($bytes, 'image/png', label: 'Front', keepFor: 24),
            new AiRunPicture(self::image('jpeg'), 'image/jpeg'),
        ]));

        [$first, $second] = $this->pictures($run);

        $this->assertSame('input', $first['side']);
        $this->assertSame(self::DISK, $first['disk']);
        $this->assertSame('image/png', $first['mime']);
        $this->assertSame('Front', $first['label']);
        $this->assertSame(strlen($bytes), $first['size']);
        $this->assertSame('2027-01-02T10:00:00+00:00', $first['expires_at']);
        $this->assertNull($second['expires_at']);
        $this->assertNotSame($first['id'], $second['id']);
        $this->assertStringStartsWith("magic-starter/ai-runs/{$run}/", $first['path']);
        $this->assertSame($bytes, Storage::disk(self::DISK)->get($first['path']));
    }

    public function test_finish_appends_the_output_pictures_and_keeps_the_input_ones(): void
    {
        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));

        $this->recorder()->finish($run, new AiRunOutcome(AiRunStatus::SUCCEEDED, pictures: [$this->picture()]));

        $this->assertSame(['input', 'output'], array_column($this->pictures($run), 'side'));
        $this->assertCount(2, Storage::disk(self::DISK)->allFiles());
        $this->assertSame(AiRunStatus::SUCCEEDED, AiRun::query()->findOrFail($run)->status);
    }

    public function test_a_cache_hit_stores_its_input_pictures(): void
    {
        $source = $this->recorder()->start(new AiRunStart(feature: 'meal.scan'));

        $run = $this->recorder()->hit(
            new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]),
            (string) $source,
        );

        $this->assertSame(['input'], array_column($this->pictures($run), 'side'));
    }

    public function test_the_type_is_read_from_the_bytes_and_anything_else_is_dropped(): void
    {
        Exceptions::fake();

        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [
            new AiRunPicture('', 'image/png'),
            new AiRunPicture('GIF', 'image/gif'),
            new AiRunPicture('not a picture', 'image/png', label: 'Text'),
            new AiRunPicture('<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/png'),
            new AiRunPicture(self::image('gif'), 'image/png'),
            new AiRunPicture(self::image('webp'), 'text/plain'),
        ]));

        $this->assertSame(['image/gif', 'image/webp'], array_column($this->pictures($run), 'mime'));
        $this->assertCount(2, Storage::disk(self::DISK)->allFiles());
        Exceptions::assertNothingReported();
    }

    public function test_a_picture_over_the_size_and_pictures_over_the_count_per_side_are_dropped(): void
    {
        $small = self::image('gif');
        config([
            'magic-starter.ai_runs.pictures.max_bytes' => strlen($small),
            'magic-starter.ai_runs.pictures.max_count' => 2,
        ]);

        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [
            new AiRunPicture($small . 'x', 'image/gif'),
            new AiRunPicture($small, 'image/gif'),
            new AiRunPicture($small, 'image/gif'),
            new AiRunPicture($small, 'image/gif'),
        ]));
        $this->recorder()->finish($run, new AiRunOutcome(AiRunStatus::SUCCEEDED, pictures: [
            new AiRunPicture($small, 'image/gif'),
        ]));

        $this->assertSame(['input', 'input', 'output'], array_column($this->pictures($run), 'side'));
        $this->assertCount(3, Storage::disk(self::DISK)->allFiles());
    }

    public function test_without_a_disk_the_pictures_are_dropped(): void
    {
        config(['magic-starter.ai_runs.pictures.disk' => null]);

        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));

        $this->assertSame([], $this->pictures($run));
        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    public function test_a_feature_whose_texts_are_not_kept_stores_no_picture(): void
    {
        MagicStarter::keepAiRunTextsUsing(static fn (string $feature): bool => false);

        $run = $this->recorder()->start(new AiRunStart(feature: 'diary.coach', pictures: [$this->picture()]));
        $this->recorder()->finish($run, new AiRunOutcome(AiRunStatus::SUCCEEDED, pictures: [$this->picture()]));
        $this->recorder()->hit(
            new AiRunStart(feature: 'diary.coach', pictures: [$this->picture()]),
            (string) $run,
        );

        $this->assertSame([], $this->pictures($run));
        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    public function test_without_the_column_runs_are_recorded_and_no_file_is_written(): void
    {
        (require __DIR__ . '/../../../database/migrations/add_pictures_to_ai_runs_table.php')->down();

        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));
        $this->recorder()->finish($run, new AiRunOutcome(AiRunStatus::SUCCEEDED, pictures: [$this->picture()]));

        $this->assertSame(AiRunStatus::SUCCEEDED, AiRun::query()->findOrFail($run)->status);
        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
        $this->assertFalse(Schema::hasColumn('ai_runs', 'pictures'));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function brokenWrites(): array
    {
        return [
            'answers false' => [false],
            'throws' => [true],
        ];
    }

    #[DataProvider('brokenWrites')]
    public function test_a_disk_that_fails_to_write_is_reported_and_does_not_fail_the_run(bool $throws): void
    {
        Exceptions::fake();
        $disk = Mockery::mock(Filesystem::class);
        $put = $disk->shouldReceive('put')->once();
        $throws ? $put->andThrow(new RuntimeException('Disk down.')) : $put->andReturnFalse();
        Storage::set(self::DISK, $disk);

        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));

        $this->assertNotNull($run);
        $this->assertSame([], $this->pictures($run));
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_files_are_deleted_when_the_column_cannot_be_saved(): void
    {
        Exceptions::fake();
        AiRun::updating(static function (AiRun $run): void {
            if ($run->isDirty('pictures')) {
                throw new RuntimeException('The column could not be saved.');
            }
        });

        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));

        $this->assertNotNull($run);
        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
        Exceptions::assertReported(RuntimeException::class);
        AiRun::flushEventListeners();
    }

    public function test_no_file_is_written_for_a_run_whose_row_is_gone(): void
    {
        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan'));
        AiRun::query()->whereKey($run)->delete();
        $disk = Mockery::spy(Filesystem::class);
        Storage::set(self::DISK, $disk);

        $this->recorder()->finish($run, new AiRunOutcome(AiRunStatus::SUCCEEDED, pictures: [$this->picture()]));

        // An empty disk would not tell a file that was never written from one written and deleted again.
        $disk->shouldNotHaveReceived('put');
        $disk->shouldNotHaveReceived('delete');
    }

    public function test_a_file_is_deleted_when_the_row_goes_while_it_is_written(): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->once()->andReturnUsing(static function (): bool {
            AiRun::query()->delete();

            return true;
        });
        $disk->shouldReceive('delete')->once()->andReturnTrue();
        Storage::set(self::DISK, $disk);

        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));

        $this->assertNotNull($run);
        $this->assertSame(0, AiRun::query()->count());
    }

    public function test_a_host_rollback_leaves_no_file(): void
    {
        $this->rolledBack(function (): void {
            $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));
            $this->recorder()->finish($run, new AiRunOutcome(AiRunStatus::SUCCEEDED, pictures: [$this->picture()]));

            $this->assertCount(2, Storage::disk(self::DISK)->allFiles());
        });

        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    public function test_an_outer_rollback_after_a_committed_nested_transaction_leaves_no_file(): void
    {
        $this->rolledBack(function (): void {
            DB::transaction(function (): void {
                $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));
            });
        });

        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    public function test_rolling_back_only_the_finish_keeps_the_input_files(): void
    {
        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));

        $this->rolledBack(function () use ($run): void {
            $this->recorder()->finish($run, new AiRunOutcome(AiRunStatus::SUCCEEDED, pictures: [$this->picture()]));
        });

        $this->assertSame(
            array_column($this->pictures($run), 'path'),
            Storage::disk(self::DISK)->allFiles(),
        );
        $this->assertSame(['input'], array_column($this->pictures($run), 'side'));
    }

    public function test_a_committed_host_transaction_keeps_the_files(): void
    {
        DB::transaction(function (): void {
            $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));
        });

        $this->assertCount(1, Storage::disk(self::DISK)->allFiles());
    }

    public function test_discard_deletes_the_files_once_the_row_is_gone_for_good(): void
    {
        $recorder = $this->recorder();
        $this->assertInstanceOf(DiscardsAiRuns::class, $recorder);
        $run = $recorder->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));

        $this->rolledBack(static fn () => $recorder->discard($run));

        $this->assertCount(1, Storage::disk(self::DISK)->allFiles(), 'The row came back, so its file stays.');

        DB::transaction(function () use ($recorder, $run): void {
            $recorder->discard($run);

            $this->assertCount(1, Storage::disk(self::DISK)->allFiles());
        });

        $this->assertNull(AiRun::query()->find($run));
        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    public function test_a_discard_waits_for_its_own_connection_and_no_other(): void
    {
        config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $recorder = $this->recorder();
        $this->assertInstanceOf(DiscardsAiRuns::class, $recorder);
        $run = $recorder->start(new AiRunStart(feature: 'meal.scan', pictures: [$this->picture()]));

        $this->rolledBack(static function () use ($recorder, $run): void {
            DB::connection('other')->transaction(static fn () => $recorder->discard($run));
        });

        $this->assertCount(1, Storage::disk(self::DISK)->allFiles(), 'The row came back, so its file stays.');

        DB::connection('other')->beginTransaction();
        $recorder->discard($run);
        DB::connection('other')->rollBack();

        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    public function test_a_picture_kept_for_ever_by_a_huge_number_of_hours_does_not_expire(): void
    {
        $run = $this->recorder()->start(new AiRunStart(feature: 'meal.scan', pictures: [
            new AiRunPicture(self::image('png'), 'image/png', keepFor: PHP_INT_MAX),
        ]));

        $this->assertTrue(Carbon::parse($this->pictures($run)[0]['expires_at'])->isFuture());
    }

    /**
     * Run `$work` inside a host transaction that rolls back.
     */
    private function rolledBack(callable $work): void
    {
        try {
            DB::transaction(static function () use ($work): never {
                $work();

                throw new RuntimeException('The host gives up.');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('The host gives up.', $exception->getMessage());
        }
    }

    private function recorder(): RecordsAiRuns
    {
        return $this->app->make(RecordsAiRuns::class);
    }

    private function picture(): AiRunPicture
    {
        return new AiRunPicture(self::image('png'), 'image/png');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pictures(int|string|null $run): array
    {
        return AiRun::query()->findOrFail($run)->storedPictures();
    }

    private static function image(string $format): string
    {
        ob_start();
        ("image{$format}")(imagecreatetruecolor(2, 2));

        return (string) ob_get_clean();
    }
}
