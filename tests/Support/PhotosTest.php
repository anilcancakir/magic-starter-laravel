<?php

namespace AnilcanCakir\MagicStarter\Tests\Support;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Support\ImageReencoder;
use AnilcanCakir\MagicStarter\Support\Photos;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use GdImage;
use Illuminate\Auth\GenericUser;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class PhotosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('photos');
    }

    public function test_a_photo_is_stored_upright_without_its_metadata(): void
    {
        $original = $this->jpegWithExif();
        $read = exif_read_data('data://image/jpeg;base64,' . base64_encode($original), null, true);
        $this->assertArrayHasKey('GPS', $read, 'The fixture carries a GPS block.');

        $path = Photos::store($this->upload('me.jpg', $original), 'profile-photos', 'photos');

        $this->assertMatchesRegularExpression('#^profile-photos/[A-Za-z0-9]{40}\.jpg$#', $path);
        $stored = (string) Storage::disk('photos')->get($path);
        $storedExif = exif_read_data('data://image/jpeg;base64,' . base64_encode($stored), null, true);
        $this->assertArrayNotHasKey('GPS', $storedExif);
        $this->assertArrayNotHasKey('IFD0', $storedExif);
        $this->assertSame([40, 80], array_slice((array) getimagesizefromstring($stored), 0, 2));
    }

    #[TestWith(['png', 'png', IMAGETYPE_PNG])]
    #[TestWith(['webp', 'webp', IMAGETYPE_WEBP])]
    #[TestWith(['gif', 'png', IMAGETYPE_PNG])]
    #[TestWith(['bmp', 'png', IMAGETYPE_PNG])]
    public function test_each_accepted_type_is_stored_as_an_image_browsers_draw(
        string $type,
        string $extension,
        int $expected,
    ): void {
        ob_start();
        ("image{$type}")($this->canvas(40, 20));

        $path = Photos::store($this->upload("me.{$type}", (string) ob_get_clean()), 'team-photos', 'photos');

        $this->assertStringEndsWith(".{$extension}", $path);
        $stored = (string) Storage::disk('photos')->get($path);
        $this->assertSame([40, 20, $expected], array_slice((array) getimagesizefromstring($stored), 0, 3));
    }

    public function test_a_photo_past_the_edge_limit_is_scaled_down(): void
    {
        ob_start();
        imagepng($this->canvas(4096, 1024));

        $path = Photos::store($this->upload('wide.png', (string) ob_get_clean()), 'profile-photos', 'photos');

        $stored = (string) Storage::disk('photos')->get($path);
        $this->assertSame([2048, 512], array_slice((array) getimagesizefromstring($stored), 0, 2));
    }

    public function test_a_jpeg_with_stray_bytes_before_a_marker_is_stored(): void
    {
        ob_start();
        imagejpeg($this->canvas(40, 20));
        $jpeg = (string) ob_get_clean();
        $afterFirstSegment = 4 + unpack('n', $jpeg, 4)[1];
        $photo = $this->upload('stray.jpg', substr_replace($jpeg, "\x00\x00\x00", $afterFirstSegment, 0));

        $path = Photos::store($photo, 'profile-photos', 'photos');

        $stored = (string) Storage::disk('photos')->get($path);
        $this->assertSame([40, 20], array_slice((array) getimagesizefromstring($stored), 0, 2));
    }

    public function test_the_pixel_limit_counts_every_frame_a_jpeg_declares(): void
    {
        ob_start();
        imagejpeg($this->canvas(40, 20));
        $jpeg = (string) ob_get_clean();
        $frame = "\xFF\xC0" . pack('nCnnC', 17, 8, 8000, 8000, 3) . "\x01\x11\x00\x02\x11\x00\x03\x11\x00";

        foreach ([$frame . substr($jpeg, 2), substr($jpeg, 2) . $frame] as $rest) {
            $photo = $this->upload('two.jpg', "\xFF\xD8" . $rest);

            $this->assertSame([8000, 8000, IMAGETYPE_JPEG], ImageReencoder::header((string) $photo->getRealPath()));

            try {
                Photos::store($photo, 'profile-photos', 'photos');
                $this->fail('The photo was stored.');
            } catch (ValidationException $exception) {
                $this->assertSame(['photo'], array_keys($exception->errors()));
            }
        }

        $this->assertSame([], Storage::disk('photos')->allFiles());
    }

    public function test_a_jpeg_full_of_frame_markers_is_measured_in_little_memory(): void
    {
        ob_start();
        imagejpeg($this->canvas(40, 20));
        $photo = $this->upload('markers.jpg', ob_get_clean() . str_repeat("\xFF\xC0", 1024 * 1024));
        $path = (string) $photo->getRealPath();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $size = ImageReencoder::header($path);

        $this->assertSame([40, 20, IMAGETYPE_JPEG], $size);
        $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    #[TestWith([50000, 50000])]
    #[TestWith([10, 10])]
    public function test_a_photo_that_cannot_be_decoded_is_refused_and_writes_nothing(int $width, int $height): void
    {
        try {
            Photos::store($this->upload('bad.png', $this->pngClaiming($width, $height)), 'profile-photos', 'photos');
            $this->fail('The photo was stored.');
        } catch (ValidationException $exception) {
            $this->assertSame(['photo'], array_keys($exception->errors()));
        }

        $this->assertSame([], Storage::disk('photos')->allFiles());
    }

    public function test_an_account_sends_ten_photos_a_minute_and_a_request_without_one_is_not_counted(): void
    {
        $limiter = RateLimiter::limiter('magic-starter-photo');
        $this->assertNotNull($limiter);

        $this->assertInstanceOf(Unlimited::class, $limiter(Request::create('/teams/1', 'PUT')));

        $request = Request::create('/teams/1', 'PUT', files: ['photo' => UploadedFile::fake()->image('team.png')]);
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 'user-1']));
        $limit = $limiter($request);

        $this->assertSame([10, 60, 'user-1'], [$limit->maxAttempts, $limit->decaySeconds, $limit->key]);
    }

    public function test_every_route_that_takes_a_photo_is_held_to_the_limit(): void
    {
        config(['magic-starter.features' => [Features::teams(), Features::profilePhotos()]]);
        Route::setRoutes(new RouteCollection);
        require __DIR__ . '/../../src/routes/api.php';

        $limited = collect(Route::getRoutes()->getRoutes())
            ->filter(static fn ($route): bool => in_array('throttle:magic-starter-photo', $route->gatherMiddleware(), true))
            ->map(static fn ($route): string => $route->methods()[0] . ' ' . $route->uri())
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['POST teams/{team}/profile-photo', 'POST user/profile-photo', 'PUT teams/{team}'], $limited);
    }

    #[RunInSeparateProcess]
    public function test_a_warning_of_the_decoder_does_not_refuse_an_image_it_read(): void
    {
        require __DIR__ . '/../Fixtures/warning_image_decoder.php';

        $path = Photos::store(UploadedFile::fake()->image('me.png', 40, 20), 'profile-photos', 'photos');

        Storage::disk('photos')->assertExists($path);
    }

    public function test_a_disk_that_refuses_the_write_does_not_answer_with_a_path(): void
    {
        Storage::shouldReceive('disk->put')->once()->andReturnFalse();

        $this->expectException(RuntimeException::class);

        Photos::store(UploadedFile::fake()->image('me.jpg'), 'profile-photos', 'photos');
    }

    private function upload(string $name, string $bytes): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function canvas(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        $this->assertInstanceOf(GdImage::class, $image);

        return $image;
    }

    /**
     * A PNG whose header claims the given size and which holds no pixel.
     */
    private function pngClaiming(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data))
            . $type . $data . pack('N', crc32($type . $data));

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            . $chunk('IEND', '');
    }

    /**
     * An 80x40 JPEG whose EXIF asks for a quarter turn and carries a GPS block.
     */
    private function jpegWithExif(): string
    {
        ob_start();
        imagejpeg($this->canvas(80, 40));
        $jpeg = (string) ob_get_clean();

        // Little-endian TIFF: IFD0 at 8 holds the orientation and the GPS pointer, the GPS IFD starts at 38.
        $payload = "Exif\x00\x00" . 'II' . pack('v', 42) . pack('V', 8)
            . pack('v', 2)
            . pack('vvVvv', 0x0112, 3, 1, 6, 0)
            . pack('vvVV', 0x8825, 4, 1, 38)
            . pack('V', 0)
            . pack('v', 2)
            . pack('vvV', 0x0000, 1, 4) . "\x02\x02\x00\x00"
            . pack('vvV', 0x0001, 2, 2) . "N\x00\x00\x00"
            . pack('V', 0);

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }
}
