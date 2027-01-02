<?php

namespace AnilcanCakir\MagicStarter\Support\AiRuns;

use AnilcanCakir\MagicStarter\Models\AiRun;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The files behind the `pictures` column of `ai_runs`: writes them for the recorder and deletes them for the
 * recorder and the prune.
 *
 * No method throws on a failing disk: the failure is reported, and a disk that answers `false` has failed too.
 * Each entry names the disk its file was written to, so it is still found after the setting changes.
 *
 * @phpstan-import-type AiRunPictureEntry from AiRun
 */
final class AiRunPictureStore
{
    public const DEFAULT_MAX_BYTES = 5242880;

    public const DEFAULT_MAX_COUNT = 8;

    private const LABEL_WIDTH = 100;

    /**
     * A century: a larger `keepFor` would overflow into the past and delete the picture at once.
     */
    private const MAX_KEEP_HOURS = 876600;

    /**
     * Shorter than any image, and the sniffer raises a notice on a string it cannot read a header from.
     */
    private const MIN_BYTES = 12;

    /**
     * The types kept, as read from the bytes, with the extension each is stored under.
     */
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    /**
     * The disk pictures are written to, or null while they are off.
     */
    public static function disk(): ?string
    {
        $disk = config('magic-starter.ai_runs.pictures.disk');

        return is_string($disk) && $disk !== '' ? $disk : null;
    }

    /**
     * How many pictures one run keeps on one side.
     */
    public static function maxCount(): int
    {
        return (int) config('magic-starter.ai_runs.pictures.max_count', self::DEFAULT_MAX_COUNT);
    }

    /**
     * Write the acceptable pictures, `$room` at most, and answer the entries of those written. A picture that is
     * too large, is not an image of a kept type or is refused by the disk is left out.
     *
     * @param  'input'|'output'  $side
     * @param  list<AiRunPicture>  $pictures
     * @return list<AiRunPictureEntry>
     */
    public static function put(string $disk, int|string $run, string $side, array $pictures, int $room): array
    {
        $maxBytes = (int) config('magic-starter.ai_runs.pictures.max_bytes', self::DEFAULT_MAX_BYTES);
        $written = [];

        foreach ($pictures as $picture) {
            if (count($written) >= $room) {
                break;
            }

            if (strlen($picture->bytes) < self::MIN_BYTES || strlen($picture->bytes) > $maxBytes) {
                continue;
            }

            try {
                $image = getimagesizefromstring($picture->bytes);

                if ($image === false || ! isset(self::EXTENSIONS[$image['mime']])) {
                    continue;
                }

                $path = "magic-starter/ai-runs/{$run}/" . Str::random(40) . '.' . self::EXTENSIONS[$image['mime']];

                if (! Storage::disk($disk)->put($path, $picture->bytes)) {
                    throw new RuntimeException("The AI run picture disk [{$disk}] refused a write.");
                }
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            $written[] = [
                'id' => Str::random(32),
                'side' => $side,
                'disk' => $disk,
                'path' => $path,
                'mime' => $image['mime'],
                'label' => $picture->label === null ? null : self::label($picture->label),
                'size' => strlen($picture->bytes),
                'expires_at' => $picture->keepFor === null
                    ? null
                    : now()->addHours(min($picture->keepFor, self::MAX_KEEP_HOURS))->toIso8601String(),
            ];
        }

        return $written;
    }

    /**
     * Delete the file of one entry and say whether it is gone.
     *
     * @param  AiRunPictureEntry  $picture
     */
    public static function delete(array $picture): bool
    {
        try {
            if (! Storage::disk($picture['disk'])->delete($picture['path'])) {
                throw new RuntimeException("The AI run picture disk [{$picture['disk']}] refused to delete [{$picture['path']}].");
            }
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return true;
    }

    /**
     * {@see self::delete()} for each entry.
     *
     * @param  list<AiRunPictureEntry>  $pictures
     */
    public static function deleteAll(array $pictures): void
    {
        foreach ($pictures as $picture) {
            self::delete($picture);
        }
    }

    /**
     * Valid UTF-8 with no NUL byte, which PostgreSQL refuses in JSON, cut to the width of a label.
     */
    private static function label(string $label): string
    {
        return mb_substr(str_replace("\0", '', mb_scrub($label, 'UTF-8')), 0, self::LABEL_WIDTH, 'UTF-8');
    }
}
