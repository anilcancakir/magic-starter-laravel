<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Enums\SupportAttachmentOrigin;
use AnilcanCakir\MagicStarter\Models\SupportMessage;
use AnilcanCakir\MagicStarter\Support\ImageReencoder;
use AnilcanCakir\MagicStarter\Support\SupportAttachmentResponse;
use AnilcanCakir\MagicStarter\Support\SupportAttachmentRules;
use AnilcanCakir\MagicStarter\Support\SupportRules;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The one write path for files on a support message.
 *
 * Work is split in two so nothing is written for a refused file: `prepare()`
 * validates every file, decodes and re-encodes each image and checks the
 * sender's daily allowance, all before the message exists; `store()` then
 * writes the prepared bytes inside the transaction that creates the message.
 *
 * An image is decoded only after {@see SupportAttachmentRules} read its size
 * from the header. It is turned upright from its EXIF orientation and
 * re-encoded with GD in its own format, which drops every metadata block
 * (GPS included), with its long edge capped at `support.attachments.stored_max_edge`.
 * A PDF is kept byte for byte. Files land on the private
 * `support.attachments.disk` under a generated name; the sender's name is
 * display text only.
 *
 * The daily allowance (`daily_files` files and `daily_kb` kilobytes per user
 * and application day) is a cache counter, raised once the message commits. It
 * counts only what the customer picked: staff files are exempt. Two uploads
 * racing the last slot may both pass; the support write limiter keeps that
 * overshoot to a handful of files.
 */
class StoreSupportAttachments
{
    /**
     * Validate, re-encode and admit the files of one message.
     *
     * @param  Authenticatable  $sender  whose daily allowance the files count against
     * @param  array<int, mixed>  $files  the `attachments` the sender picked
     * @param  SupportAttachmentOrigin  $origin  where `$files` came from
     * @return list<array{origin: SupportAttachmentOrigin, name: string, mime: string, extension: string,
     *                    contents: string, width: int|null, height: int|null}>
     *
     * @throws ValidationException a refused file, keyed `attachments.N`, or the allowance, keyed `attachments`
     */
    public function prepare(
        Authenticatable $sender,
        array $files,
        SupportAttachmentOrigin $origin = SupportAttachmentOrigin::UPLOAD,
    ): array {
        // 1. Type, extension, size and header dimensions, before any pixel is decoded.
        Validator::make(
            [
                'attachments' => $files,
            ],
            SupportAttachmentRules::attachments(),
            SupportRules::messages(),
        )->validate();

        // 2. Re-encode each image, keep each PDF as sent.
        $prepared = [];

        foreach (array_values($files) as $index => $file) {
            /** @var UploadedFile $file */
            $prepared[] = $this->prepareOne($file, "attachments.{$index}", $origin);
        }

        // 3. The allowance counts what would be stored, so a re-encode that shrinks a photo costs less.
        //    Only the customer's own picks count: the allowance caps what a customer chooses to push onto the disk.
        $this->assertWithinAllowance($sender, $this->countable($prepared));

        return $prepared;
    }

    /**
     * Write the prepared files onto `$message` and count them against the sender's allowance.
     *
     * Call inside the transaction that creates the message: the written files
     * are deleted if it rolls back, and the allowance moves only once it commits.
     *
     * @param  list<array{origin: SupportAttachmentOrigin, name: string, mime: string, extension: string,
     *                    contents: string, width: int|null, height: int|null}>  $prepared  from {@see self::prepare()}
     *
     * @throws RuntimeException when the disk refuses a write
     */
    public function store(SupportMessage $message, array $prepared, Authenticatable $sender): void
    {
        if ($prepared === []) {
            return;
        }

        $diskName = (string) config('magic-starter.support.attachments.disk', 'local');
        $disk = Storage::disk($diskName);
        $written = [];

        DB::afterRollBack(static function () use ($disk, &$written): void {
            $disk->delete($written);
        });

        foreach ($prepared as $file) {
            $path = "support/{$message->conversation_id}/" . Str::uuid() . ".{$file['extension']}";

            if (! $disk->put($path, $file['contents'])) {
                throw new RuntimeException("The support attachment disk [{$diskName}] refused a write.");
            }

            $written[] = $path;

            $message->attachments()->create([
                'conversation_id' => $message->conversation_id,
                'origin' => $file['origin'],
                'disk' => $diskName,
                'path' => $path,
                'original_name' => $file['name'],
                'mime' => $file['mime'],
                'size' => strlen($file['contents']),
                'width' => $file['width'],
                'height' => $file['height'],
            ]);
        }

        DB::afterCommit(function () use ($sender, $prepared): void {
            $this->countAgainstAllowance($sender, $this->countable($prepared));
        });
    }

    /**
     * The prepared files that count against a daily allowance: the customer's uploads alone.
     *
     * Staff files are not the customer's at all.
     *
     * @param  list<array{origin: SupportAttachmentOrigin, name: string, mime: string, extension: string,
     *                    contents: string, width: int|null, height: int|null}>  $prepared
     * @return list<array{origin: SupportAttachmentOrigin, name: string, mime: string, extension: string,
     *                    contents: string, width: int|null, height: int|null}>
     */
    private function countable(array $prepared): array
    {
        return array_values(array_filter(
            $prepared,
            static fn (array $file): bool => $file['origin'] === SupportAttachmentOrigin::UPLOAD,
        ));
    }

    /**
     * @return array{origin: SupportAttachmentOrigin, name: string, mime: string, extension: string,
     *               contents: string, width: int|null, height: int|null}
     *
     * @throws ValidationException
     */
    private function prepareOne(UploadedFile $file, string $attribute, SupportAttachmentOrigin $origin): array
    {
        $name = $this->displayName($file);

        if ($file->getMimeType() === SupportAttachmentResponse::PDF) {
            return [
                'origin' => $origin,
                'name' => $name,
                'mime' => SupportAttachmentResponse::PDF,
                'extension' => 'pdf',
                'contents' => (string) file_get_contents($file->getRealPath()),
                'width' => null,
                'height' => null,
            ];
        }

        return [
            'origin' => $origin,
            'name' => $name,
            ...$this->reencode($file, $attribute),
        ];
    }

    /**
     * Re-encode one image, upright and within `support.attachments.stored_max_edge`.
     *
     * @return array{mime: string, extension: string, contents: string, width: int, height: int}
     *
     * @throws ValidationException when the bytes behind a valid header do not decode
     */
    private function reencode(UploadedFile $file, string $attribute): array
    {
        return app(ImageReencoder::class)->reencode(
            (string) $file->getRealPath(),
            (int) config('magic-starter.support.attachments.stored_max_edge', 2048),
        ) ?? throw $this->unreadable($attribute);
    }

    /**
     * The sender's file name, reduced to something safe to show and to put in a header.
     */
    private function displayName(UploadedFile $file): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', $file->getClientOriginalName()));

        return Str::limit($name === '' ? 'file' : $name, 255, '');
    }

    /**
     * @param  list<array{contents: string}>  $prepared
     *
     * @throws ValidationException
     */
    private function assertWithinAllowance(Authenticatable $sender, array $prepared): void
    {
        if ($prepared === []) {
            return;
        }

        [$filesKey, $bytesKey] = $this->allowanceKeys($sender);

        $files = (int) Cache::get($filesKey, 0) + count($prepared);
        $bytes = (int) Cache::get($bytesKey, 0) + $this->bytes($prepared);

        if ($files > (int) config('magic-starter.support.attachments.daily_files', 30)
            || $bytes > (int) config('magic-starter.support.attachments.daily_kb', 102400) * 1024) {
            throw ValidationException::withMessages([
                'attachments' => __('magic-starter::support.attachments.daily_limit'),
            ]);
        }
    }

    /**
     * @param  list<array{contents: string}>  $prepared
     */
    private function countAgainstAllowance(Authenticatable $sender, array $prepared): void
    {
        [$filesKey, $bytesKey] = $this->allowanceKeys($sender);
        $expires = now()->endOfDay()->addMinute();

        foreach ([
            $filesKey => count($prepared),
            $bytesKey => $this->bytes($prepared),
        ] as $key => $by) {
            Cache::add($key, 0, $expires);
            Cache::increment($key, $by);
        }
    }

    /**
     * @return array{0: string, 1: string} the file and the byte counter of the sender's current day
     */
    private function allowanceKeys(Authenticatable $sender): array
    {
        $prefix = 'magic-starter:support-attachments:' . $sender->getAuthIdentifier() . ':' . now()->toDateString();

        return [
            "{$prefix}:files",
            "{$prefix}:bytes",
        ];
    }

    /**
     * @param  list<array{contents: string}>  $prepared
     */
    private function bytes(array $prepared): int
    {
        return array_sum(array_map(static fn (array $file): int => strlen($file['contents']), $prepared));
    }

    private function unreadable(string $attribute): ValidationException
    {
        return ValidationException::withMessages([
            $attribute => __(SupportRules::packageKey('file_unreadable', 'image') ?? 'validation.image', [
                'attribute' => $attribute,
            ]),
        ]);
    }
}
