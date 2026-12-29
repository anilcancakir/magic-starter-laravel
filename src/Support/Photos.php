<?php

namespace AnilcanCakir\MagicStarter\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The one write path for a profile or team photo.
 *
 * The photo is stored as {@see ImageReencoder} writes it, so its metadata does
 * not reach the disk, which may serve it to anybody.
 */
final class Photos
{
    /**
     * Longest edge of a stored photo in pixels.
     */
    private const MAX_EDGE = 2048;

    /**
     * Most pixels a header may claim. Decoded they take four bytes each, 80 MB of PHP's default 128 MB.
     */
    private const MAX_PIXELS = 20000000;

    /**
     * Store the photo under a random name.
     *
     * No visibility option: on an S3-compatible CDN it rides on the write as an
     * ACL. The disk itself decides whether the file is public.
     *
     * @param  string  $directory  Directory on `$disk`, without a trailing slash.
     * @return string the path on the disk
     *
     * @throws ValidationException keyed `photo`, when the file does not decode or claims too many pixels
     * @throws RuntimeException when the disk refuses the write
     */
    public static function store(UploadedFile $photo, string $directory, string $disk): string
    {
        $path = (string) $photo->getRealPath();
        $size = ImageReencoder::header($path);

        if ($size !== false && $size[0] * $size[1] > self::MAX_PIXELS) {
            throw self::refused('validation.dimensions');
        }

        $image = app(ImageReencoder::class)->reencode($path, self::MAX_EDGE) ?? throw self::refused('validation.image');
        $stored = "{$directory}/" . Str::random(40) . ".{$image['extension']}";

        if (! Storage::disk($disk)->put($stored, $image['contents'])) {
            throw new RuntimeException("The photo disk [{$disk}] refused a write.");
        }

        return $stored;
    }

    private static function refused(string $key): ValidationException
    {
        return ValidationException::withMessages([
            'photo' => __($key, [
                'attribute' => 'photo',
            ]),
        ]);
    }
}
