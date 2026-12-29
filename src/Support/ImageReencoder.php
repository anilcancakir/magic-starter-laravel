<?php

namespace AnilcanCakir\MagicStarter\Support;

use ErrorException;
use GdImage;
use RuntimeException;

/**
 * Rewrites an uploaded image from its pixels alone.
 *
 * The image is turned upright from its EXIF orientation and written again with
 * GD, which drops every metadata block, GPS included. JPEG and WebP keep their
 * format; any other image GD reads becomes a PNG, an animation its first frame.
 *
 * Decoding allocates every pixel the header claims, so bound the size from
 * `getimagesize()` first.
 */
class ImageReencoder
{
    /**
     * The quality a JPEG or WebP is written at.
     */
    private const LOSSY_QUALITY = 85;

    /**
     * Decode, cap, turn upright and encode the image at `$path`.
     *
     * @param  int  $maxEdge  Longest edge of the result in pixels; a smaller image keeps its size.
     * @return array{mime: string, extension: string, contents: string, width: int, height: int}|null null when the
     *                                                                                                bytes do not decode
     */
    public function reencode(string $path, int $maxEdge): ?array
    {
        $size = getimagesize($path);
        $image = $size === false ? null : $this->decode($path);

        if ($size === false || $image === null) {
            return null;
        }

        $type = $size[2];

        // 1. Cap the long edge first: a quarter turn keeps the long edge, so the rotation below copies the small
        //    image rather than the full-size one.
        $image = $this->capped($image, $maxEdge);

        // 2. Apply the orientation the camera recorded, since the EXIF that carried it is about to go.
        if ($type === IMAGETYPE_JPEG) {
            $image = $this->upright($image, $this->orientation($path));
        }

        // 3. Write the pixels alone.
        [$mime, $extension] = match ($type) {
            IMAGETYPE_JPEG => ['image/jpeg', 'jpg'],
            IMAGETYPE_WEBP => ['image/webp', 'webp'],
            default => ['image/png', 'png'],
        };

        return [
            'mime' => $mime,
            'extension' => $extension,
            'contents' => $this->encode($image, $type),
            'width' => imagesx($image),
            'height' => imagesy($image),
        ];
    }

    /**
     * The result alone tells whether the file is bad: PHP's bundled GD also warns about flaws it reads past, such as a
     * wrong colour profile in a PNG, and Laravel would raise that warning as an ErrorException.
     */
    private function decode(string $path): ?GdImage
    {
        $bytes = (string) file_get_contents($path);

        set_error_handler(static fn (): bool => true);

        try {
            $image = imagecreatefromstring($bytes);
        } finally {
            restore_error_handler();
        }

        return $image instanceof GdImage ? $image : null;
    }

    /**
     * The EXIF orientation of a JPEG, 1 (upright) when it records none.
     *
     * A malformed EXIF block is read as upright: the orientation is advisory,
     * the block is dropped on re-encode, and refusing the photo over it would
     * refuse what most cameras write.
     */
    private function orientation(string $path): int
    {
        try {
            $exif = exif_read_data($path);
        } catch (ErrorException) {
            return 1;
        }

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }

    /**
     * Rotate and mirror an image so it displays as the camera meant it to.
     *
     * The angles are counter-clockwise, as `imagerotate()` takes them.
     */
    private function upright(GdImage $image, int $orientation): GdImage
    {
        [$angle, $mirror] = match ($orientation) {
            2 => [0, true],
            3 => [180, false],
            4 => [180, true],
            5 => [270, true],
            6 => [270, false],
            7 => [90, true],
            8 => [90, false],
            default => [0, false],
        };

        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0)
                ?: throw new RuntimeException('GD could not rotate the image.');
        }

        if ($mirror) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    /**
     * The image in true colour with its long edge at most `$maxEdge`, transparency kept.
     *
     * A palette image within the cap is converted in place; one past it is
     * converted by the resample into a true-colour canvas, with no full-size copy.
     */
    private function capped(GdImage $image, int $maxEdge): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);

        if (max($width, $height) <= $maxEdge) {
            imagepalettetotruecolor($image);

            return $image;
        }

        $ratio = $maxEdge / max($width, $height);
        $targetWidth = max(1, (int) round($width * $ratio));
        $targetHeight = max(1, (int) round($height * $ratio));

        $scaled = imagecreatetruecolor($targetWidth, $targetHeight)
            ?: throw new RuntimeException('GD could not allocate the resized image.');
        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        imagecopyresampled($scaled, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return $scaled;
    }

    private function encode(GdImage $image, int $type): string
    {
        $stream = fopen('php://memory', 'w+b')
            ?: throw new RuntimeException('Could not open a memory stream for the image.');

        imagealphablending($image, false);
        imagesavealpha($image, true);

        match ($type) {
            IMAGETYPE_JPEG => imagejpeg($image, $stream, self::LOSSY_QUALITY),
            IMAGETYPE_WEBP => imagewebp($image, $stream, self::LOSSY_QUALITY),
            default => imagepng($image, $stream),
        };

        rewind($stream);
        $contents = (string) stream_get_contents($stream);
        fclose($stream);

        return $contents;
    }
}
