<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Bridges;

use Closure;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Throwable;

/**
 * Optional bridge for `spatie/laravel-medialibrary` with zero hard dependencies.
 *
 * Copies a Media object's file or stream into a UUID-isolated local scratch path,
 * exposes an `OcrDocumentInput`, and guarantees cleanup after use.
 *
 * @api
 */
final class SpatieMediaBridge
{
    public const string MEDIA_CLASS = 'Spatie\\MediaLibrary\\MediaCollections\\Models\\Media';

    public function __construct(
        private readonly ScratchFileManager $scratch = new ScratchFileManager,
    ) {}

    public static function isAvailable(): bool
    {
        return class_exists(self::MEDIA_CLASS);
    }

    public static function isMediaObject(mixed $media): bool
    {
        return is_object($media) && is_a($media, self::MEDIA_CLASS);
    }

    /**
     * Materialize a Spatie Media record into an isolated scratch `OcrDocumentInput`
     * and guarantee scratch directory removal on exit.
     *
     * @template TReturn
     *
     * @param  Closure(OcrDocumentInput): TReturn  $callback
     * @return TReturn
     */
    public function withOcrInput(
        object $media,
        Closure $callback,
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): mixed {
        $allocated = $this->allocateInput($media, $pdfPassword);

        try {
            return $callback($allocated['input']);
        } finally {
            ($allocated['cleanup'])();
        }
    }

    /**
     * Copy a Spatie Media record into isolated scratch storage and return the input
     * alongside a cleanup closure for callers unable to use `withOcrInput()`.
     *
     * @return array{input: OcrDocumentInput, cleanup: Closure(): bool}
     */
    public function allocateInput(
        object $media,
        #[\SensitiveParameter] ?string $pdfPassword = null,
    ): array {
        if (! self::isMediaObject($media)) {
            throw new InvalidArgumentException(
                'Expected an instance of '.self::MEDIA_CLASS.'; received '.$media::class.'.',
            );
        }

        $originalFilename = $this->readStringAttribute($media, 'file_name') ?? 'document.bin';
        $mimeType = $this->readStringAttribute($media, 'mime_type');
        $disk = $this->readStringAttribute($media, 'disk');
        $collectionName = $this->readStringAttribute($media, 'collection_name');
        $mediaId = $this->readMediaId($media);
        $relativePath = $this->invokeStringMethod($media, 'getPathRelativeToRoot');

        $extension = pathinfo($originalFilename, PATHINFO_EXTENSION);
        $slot = $this->scratch->allocate($extension !== '' ? $extension : 'bin');

        try {
            $this->copyMediaToPath($media, $disk, $relativePath, $slot['path']);

            if (PHP_OS_FAMILY !== 'Windows') {
                @chmod($slot['path'], 0600);
            }

            $baseInput = OcrDocumentInput::fromPath(
                path: $slot['path'],
                originalFilename: $originalFilename,
                mimeType: $mimeType !== null && $mimeType !== '' ? $mimeType : null,
                pdfPassword: $pdfPassword,
            );

            $input = new OcrDocumentInput(
                path: $baseInput->path,
                originalFilename: $baseInput->originalFilename,
                mimeType: $baseInput->mimeType,
                fileHash: $baseInput->fileHash,
                sizeBytes: $baseInput->sizeBytes,
                disk: $disk,
                storagePath: $relativePath,
                pdfPassword: $pdfPassword,
                metadata: [
                    'source' => 'spatie_media',
                    'media_id' => $mediaId,
                    'collection_name' => $collectionName,
                ],
            );
        } catch (Throwable $e) {
            $this->scratch->cleanupDirectory($slot['dir']);

            throw $e;
        }

        $dir = $slot['dir'];
        $scratch = $this->scratch;

        return [
            'input' => $input,
            'cleanup' => static fn (): bool => $scratch->cleanupDirectory($dir),
        ];
    }

    private function copyMediaToPath(object $media, ?string $disk, ?string $relativePath, string $destination): void
    {
        $streamCallable = [$media, 'stream'];
        if (is_callable($streamCallable)) {
            $stream = $streamCallable();
            if (is_resource($stream)) {
                try {
                    $this->writeStreamToPath($stream, $destination);

                    return;
                } finally {
                    fclose($stream);
                }
            }
        }

        $localPath = $this->invokeStringMethod($media, 'getPath');
        if ($localPath !== null && is_file($localPath)) {
            if (! @copy($localPath, $destination)) {
                throw new SecurityViolationException(
                    'Failed to copy media file into isolated OCR scratch storage.',
                    'scratch_copy_failed',
                );
            }

            return;
        }

        if ($disk !== null && $disk !== '' && $relativePath !== null && $relativePath !== '') {
            $diskStream = Storage::disk($disk)->readStream($relativePath);
            if (is_resource($diskStream)) {
                try {
                    $this->writeStreamToPath($diskStream, $destination);

                    return;
                } finally {
                    fclose($diskStream);
                }
            }
        }

        throw new SecurityViolationException(
            'Unable to read file stream or local path from Media object.',
            'media_source_unreadable',
        );
    }

    /**
     * @param  resource  $source
     */
    private function writeStreamToPath(mixed $source, string $destination): void
    {
        $target = @fopen($destination, 'wb');
        if ($target === false) {
            throw new SecurityViolationException(
                'Unable to open isolated OCR scratch file for writing.',
                'scratch_write_failed',
            );
        }

        try {
            $copied = stream_copy_to_stream($source, $target);
            if ($copied === false) {
                throw new SecurityViolationException(
                    'Failed to stream media contents into isolated OCR scratch storage.',
                    'scratch_copy_failed',
                );
            }
        } finally {
            fclose($target);
        }
    }

    private function readStringAttribute(object $media, string $attribute): ?string
    {
        $getter = [$media, 'getAttribute'];
        if (is_callable($getter)) {
            $value = $getter($attribute);

            return is_string($value) ? $value : null;
        }

        $vars = get_object_vars($media);
        $value = $vars[$attribute] ?? null;

        return is_string($value) ? $value : null;
    }

    private function readMediaId(object $media): int|string|null
    {
        $keyGetter = [$media, 'getKey'];
        if (is_callable($keyGetter)) {
            $key = $keyGetter();
            if (is_int($key) || is_string($key)) {
                return $key;
            }
        }

        $attrGetter = [$media, 'getAttribute'];
        if (is_callable($attrGetter)) {
            $id = $attrGetter('id');
            if (is_int($id) || is_string($id)) {
                return $id;
            }
        }

        return null;
    }

    private function invokeStringMethod(object $media, string $method): ?string
    {
        $callable = [$media, $method];
        if (! is_callable($callable)) {
            return null;
        }

        $value = $callable();

        return is_string($value) && $value !== '' ? $value : null;
    }
}
